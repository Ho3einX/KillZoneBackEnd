<?php

declare(strict_types=1);

namespace App\Modules\Rooms;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Core\Lang;
use App\Modules\Notifications\NotificationService;
use App\Repositories\RoomRepository;
use App\Repositories\UserRepository;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Uuid;

/**
 * Team registration requests and room invitations. Each invited member decides
 * independently; each acceptance runs the shared registration engine (own
 * wallet, own seat). One member's rejection/failure never affects the others.
 */
final class RoomInvitationService
{
    private const FAIL_REASONS = [
        'insufficient_balance' => 'insufficient_balance',
        'restricted' => 'restricted',
        'room_full' => 'room_full',
        'slot_full' => 'slot_full',
        'seat_taken' => 'slot_full',
        'registration_closed' => 'registration_closed',
        'already_registered' => 'already_registered',
        'account_inactive' => 'account_inactive',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly RoomRepository $rooms,
        private readonly UserRepository $users,
        private readonly RoomRegistrationService $engine,
        private readonly NotificationService $notifications,
        private readonly AuditService $audit,
        private readonly SettingsService $settings,
    ) {
    }

    private function team(string $publicId): array
    {
        $t = $this->db->one("SELECT * FROM teams WHERE public_id = ?", [$publicId]);
        if (!$t || $t['status'] !== 'active') {
            throw ApiException::unprocessable('teams.inactive');
        }
        return $t;
    }

    private function createInvitation(array $room, int $inviteeId, string $kind, string $inviterType, int $inviterId, ?int $teamId, ?int $slot, ?int $requestId): array
    {
        try {
            $id = $this->db->insert('room_invitations', [
                'public_id' => Uuid::v4(),
                'room_id' => $room['id'],
                'team_request_id' => $requestId,
                'team_id' => $teamId,
                'slot_number' => $slot,
                'inviter_type' => $inviterType,
                'inviter_id' => $inviterId,
                'invitee_user_id' => $inviteeId,
                'kind' => $kind,
                'status' => 'pending',
                'pending_flag' => 1,
                'created_at' => Clock::db(),
            ]);
        } catch (\PDOException $e) {
            if (Database::isDuplicateKey($e)) {
                throw ApiException::conflict('rooms.invitation_exists');
            }
            throw $e;
        }
        return $this->db->one('SELECT * FROM room_invitations WHERE id = ?', [$id]);
    }

    /** Leader requests registration of the whole team into a specific team slot. */
    public function requestTeamRegistration(int $leaderId, string $roomPublicId, string $teamPublicId, int $slot): array
    {
        $out = $this->db->transaction(function () use ($leaderId, $roomPublicId, $teamPublicId, $slot) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            if ($room['status'] !== 'open') {
                throw ApiException::unprocessable($room['status'] === 'full' ? 'rooms.room_full' : 'rooms.registration_closed');
            }
            $team = $this->team($teamPublicId);
            if ((int) $team['leader_user_id'] !== $leaderId) {
                throw ApiException::forbidden('teams.not_leader');
            }
            if ($room['team_format'] === 'solo' || (int) $team['size'] !== (int) $room['slot_size']) {
                throw ApiException::unprocessable('rooms.team_size_mismatch');
            }
            if ($slot < 1 || $slot > (int) $room['slot_count']) {
                throw new ApiException('rooms.seat_invalid', 422, [], [], 'seat_invalid');
            }
            try {
                $reqId = $this->db->insert('room_team_requests', [
                    'room_id' => $room['id'], 'team_id' => $team['id'], 'leader_user_id' => $leaderId,
                    'slot_number' => $slot, 'status' => 'open', 'open_flag' => 1, 'created_at' => Clock::db(),
                ]);
            } catch (\PDOException $e) {
                if (Database::isDuplicateKey($e)) {
                    throw ApiException::conflict('rooms.team_registration_pending');
                }
                throw $e;
            }
            $members = $this->db->column("SELECT user_id FROM team_members WHERE team_id = ? AND status = 'active' ORDER BY role = 'leader' DESC, id", [$team['id']]);
            $invitations = [];
            foreach ($members as $uid) {
                $uid = (int) $uid;
                if ($this->rooms->activeRegistration((int) $room['id'], $uid)) {
                    $invitations[] = ['user_id' => $uid, 'status' => 'failed', 'fail_reason' => 'already_registered'];
                    continue;
                }
                try {
                    $inv = $this->createInvitation($room, $uid, 'team_registration', 'user', $leaderId, (int) $team['id'], $slot, $reqId);
                } catch (ApiException) {
                    $invitations[] = ['user_id' => $uid, 'status' => 'failed', 'fail_reason' => 'already_registered'];
                    continue;
                }
                $invitations[] = ['user_id' => $uid, 'invitation' => $inv];
            }
            $this->audit->log('rooms.team_registration_requested', 'room', $room['id'], null, ['team_id' => (int) $team['id'], 'slot' => $slot, 'request_id' => $reqId]);
            return [$room, $team, $reqId, $invitations];
        });
        [$room, $team, $reqId, $invitations] = $out;
        $results = [];
        $autoLeader = $this->settings->bool('rooms.leader_auto_accept');
        foreach ($invitations as $i) {
            if (!isset($i['invitation'])) {
                $results[] = ['user_id' => $this->publicUserId($i['user_id']), 'status' => $i['status'], 'fail_reason' => $i['fail_reason'], 'fail_reason_label' => Lang::label('failure_reason', $i['fail_reason'])];
                continue;
            }
            $inv = $i['invitation'];
            if ($autoLeader && (int) $inv['invitee_user_id'] === $leaderId) {
                $res = $this->accept($leaderId, $inv['public_id']);
                $results[] = ['user_id' => $this->publicUserId($leaderId), 'status' => $res['status'], 'fail_reason' => $res['fail_reason'] ?? null, 'invitation_id' => $inv['public_id']];
                continue;
            }
            $this->notifications->notifyUser((int) $inv['invitee_user_id'], 'room_team_invitation', ['team' => $team['name'], 'room' => RoomPresenter::displayName($room)], 'invitation', $inv['public_id']);
            $results[] = ['user_id' => $this->publicUserId((int) $inv['invitee_user_id']), 'status' => 'pending', 'invitation_id' => $inv['public_id']];
        }
        return ['request_id' => $reqId, 'room_id' => $room['public_id'], 'team_id' => $team['public_id'], 'slot_number' => $slot, 'members' => $results];
    }

    private function publicUserId(int $id): ?string
    {
        return $this->db->value('SELECT public_id FROM users WHERE id = ?', [$id]);
    }

    /** Leader invites ONE team member to participate without registering the whole team. */
    public function inviteTeamMember(int $leaderId, string $roomPublicId, string $teamPublicId, string $userPublicId, ?int $slot): array
    {
        $invitee = $this->users->findByPublicId($userPublicId) ?? throw ApiException::notFound();
        [$room, $team, $inv] = $this->db->transaction(function () use ($leaderId, $roomPublicId, $teamPublicId, $invitee, $slot) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            if ($room['status'] !== 'open') {
                throw ApiException::unprocessable('rooms.registration_closed');
            }
            $team = $this->team($teamPublicId);
            if ((int) $team['leader_user_id'] !== $leaderId) {
                throw ApiException::forbidden('teams.not_leader');
            }
            if (!$this->db->value("SELECT 1 FROM team_members WHERE team_id = ? AND user_id = ? AND status = 'active'", [$team['id'], $invitee['id']])) {
                throw ApiException::unprocessable('teams.not_member');
            }
            if ($slot !== null && ($slot < 1 || $slot > (int) $room['slot_count'])) {
                throw new ApiException('rooms.seat_invalid', 422, [], [], 'seat_invalid');
            }
            if ($this->rooms->activeRegistration((int) $room['id'], (int) $invitee['id'])) {
                throw new ApiException('rooms.already_registered', 409, [], [], 'already_registered');
            }
            $inv = $this->createInvitation($room, (int) $invitee['id'], 'team_member', 'user', $leaderId, (int) $team['id'], $slot, null);
            $this->audit->log('rooms.member_invited', 'room', $room['id'], null, ['team_id' => (int) $team['id'], 'user_id' => (int) $invitee['id']]);
            return [$room, $team, $inv];
        });
        $this->notifications->notifyUser((int) $invitee['id'], 'room_team_invitation', ['team' => $team['name'], 'room' => RoomPresenter::displayName($room)], 'invitation', $inv['public_id']);
        return $this->present($inv);
    }

    /** Staff direct invitation of any user. */
    public function inviteDirect(AuthContext $actor, string $roomPublicId, string $userPublicId, ?int $slot): array
    {
        $invitee = $this->users->findByPublicId($userPublicId) ?? throw ApiException::notFound();
        [$room, $inv] = $this->db->transaction(function () use ($actor, $roomPublicId, $invitee, $slot) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            if ($room['status'] !== 'open') {
                throw ApiException::unprocessable('rooms.registration_closed');
            }
            if ($this->rooms->activeRegistration((int) $room['id'], (int) $invitee['id'])) {
                throw new ApiException('rooms.already_registered', 409, [], [], 'already_registered');
            }
            $inv = $this->createInvitation($room, (int) $invitee['id'], 'direct', $actor->type, $actor->id, null, $slot, null);
            $this->audit->log('rooms.direct_invited', 'room', $room['id'], null, ['user_id' => (int) $invitee['id']]);
            return [$room, $inv];
        });
        $this->notifications->notifyUser((int) $invitee['id'], 'room_invitation', ['room' => RoomPresenter::displayName($room)], 'invitation', $inv['public_id']);
        return $this->present($inv);
    }

    public function present(array $inv): array
    {
        $room = $this->rooms->find((int) $inv['room_id']);
        $team = $inv['team_id'] ? $this->db->one('SELECT public_id, name FROM teams WHERE id = ?', [$inv['team_id']]) : null;
        return [
            'id' => $inv['public_id'],
            'kind' => $inv['kind'],
            'status' => $inv['status'],
            'status_label' => Lang::label('invitation_status', $inv['status']),
            'fail_reason' => $inv['fail_reason'],
            'fail_reason_label' => $inv['fail_reason'] ? Lang::label('failure_reason', $inv['fail_reason']) : null,
            'room' => ['id' => $room['public_id'], 'display_name' => RoomPresenter::displayName($room), 'entry_fee' => (int) $room['entry_fee'], 'is_free' => !(bool) $room['is_paid'], 'status' => $room['status']],
            'team' => $team ? ['id' => $team['public_id'], 'name' => $team['name']] : null,
            'slot_number' => $inv['slot_number'] !== null ? (int) $inv['slot_number'] : null,
            'created_at' => Clock::iso($inv['created_at']),
            'decided_at' => Clock::iso($inv['decided_at']),
        ];
    }

    public function mine(int $userId, bool $pendingOnly): array
    {
        $rows = $this->db->all(
            'SELECT * FROM room_invitations WHERE invitee_user_id = ?' . ($pendingOnly ? " AND status = 'pending'" : '') . ' ORDER BY id DESC LIMIT 100',
            [$userId]
        );
        return array_map(fn ($i) => $this->present($i), $rows);
    }

    /**
     * Accept: atomically claims the pending invitation and runs the engine.
     * Idempotent: re-accepting returns the stored outcome. Failures are recorded
     * with a safe reason and reported to the team leader.
     */
    public function accept(int $userId, string $invitationPublicId): array
    {
        $peek = $this->db->one('SELECT * FROM room_invitations WHERE public_id = ? AND invitee_user_id = ?', [$invitationPublicId, $userId]);
        if (!$peek) {
            throw ApiException::notFound();
        }
        $outcome = $this->db->transaction(function () use ($userId, $peek) {
            $room = $this->rooms->find((int) $peek['room_id'], true);            // lock order: room first
            $inv = $this->db->one('SELECT * FROM room_invitations WHERE id = ? FOR UPDATE', [$peek['id']]);
            if ($inv['status'] !== 'pending') {
                return ['inv' => $inv, 'room' => $room, 'replay' => true];
            }
            $source = match ($inv['kind']) { 'team_registration' => 'team', 'team_member' => 'team_member', default => 'direct' };
            try {
                $reg = $this->db->transaction(fn () => $this->engine->registerLocked($room, $userId, [
                    'source' => $source,
                    'team_id' => $inv['team_id'] !== null ? (int) $inv['team_id'] : null,
                    'slot_number' => $inv['slot_number'] !== null ? (int) $inv['slot_number'] : null,
                    'invitation_id' => (int) $inv['id'],
                ]));
                $this->db->update('room_invitations', ['status' => 'accepted', 'pending_flag' => null, 'registration_id' => $reg['id'], 'decided_at' => Clock::db()], 'id = ?', [$inv['id']]);
                $inv = $this->db->one('SELECT * FROM room_invitations WHERE id = ?', [$inv['id']]);
                return ['inv' => $inv, 'room' => $room, 'reg' => $reg];
            } catch (ApiException $e) {
                $reason = self::FAIL_REASONS[$e->code()] ?? 'registration_closed';
                $this->db->update('room_invitations', ['status' => 'failed', 'pending_flag' => null, 'fail_reason' => $reason, 'decided_at' => Clock::db()], 'id = ?', [$inv['id']]);
                $this->audit->log('rooms.invitation_failed', 'room', $room['id'], null, ['invitation_id' => (int) $inv['id'], 'reason' => $reason]);
                $inv = $this->db->one('SELECT * FROM room_invitations WHERE id = ?', [$inv['id']]);
                return ['inv' => $inv, 'room' => $room, 'error' => $e];
            }
        });
        $inv = $outcome['inv'];
        $room = $outcome['room'];
        if (empty($outcome['replay'])) {
            $this->notifyLeader($inv, $room, $userId);
            if ($inv['status'] === 'accepted') {
                $this->notifications->notifyUser($userId, 'room_registered', ['room' => RoomPresenter::displayName($room)], 'room', $room['public_id']);
            }
        }
        $res = $this->present($inv);
        if (isset($outcome['reg'])) {
            $res['registration'] = $this->engine->presentRegistration($outcome['reg']);
        }
        return $res;
    }

    public function reject(int $userId, string $invitationPublicId): array
    {
        $peek = $this->db->one('SELECT * FROM room_invitations WHERE public_id = ? AND invitee_user_id = ?', [$invitationPublicId, $userId]) ?? throw ApiException::notFound();
        $n = $this->db->run(
            "UPDATE room_invitations SET status = 'rejected', pending_flag = NULL, fail_reason = 'rejected', decided_at = ? WHERE id = ? AND status = 'pending'",
            [Clock::db(), $peek['id']]
        )->rowCount();
        if ($n !== 1) {
            throw ApiException::conflict('rooms.invitation_not_pending');
        }
        $inv = $this->db->one('SELECT * FROM room_invitations WHERE id = ?', [$peek['id']]);
        $room = $this->rooms->find((int) $inv['room_id']);
        $this->audit->log('rooms.invitation_rejected', 'room', $room['id'], null, ['invitation_id' => (int) $inv['id']]);
        $this->notifyLeader($inv, $room, $userId);
        return $this->present($inv);
    }

    private function notifyLeader(array $inv, array $room, int $userId): void
    {
        if ($inv['team_id'] === null || $inv['inviter_type'] !== 'user' || (int) $inv['inviter_id'] === $userId) {
            return;
        }
        $user = $this->users->find($userId);
        $name = RoomPresenter::displayName($room);
        if ($inv['status'] === 'accepted') {
            $this->notifications->notifyUser((int) $inv['inviter_id'], 'room_member_registered', ['user' => $user['display_name'], 'room' => $name], 'room', $room['public_id']);
        } elseif (in_array($inv['status'], ['failed', 'rejected'], true)) {
            $this->notifications->notifyUser((int) $inv['inviter_id'], 'room_member_failed', [
                'user' => $user['display_name'], 'room' => $name, 'reason' => Lang::label('failure_reason', $inv['fail_reason'] ?? 'rejected'),
            ], 'room', $room['public_id'], ['reason' => $inv['fail_reason']]);
        }
    }
}
