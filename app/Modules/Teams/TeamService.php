<?php

declare(strict_types=1);

namespace App\Modules\Teams;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Database;
use App\Core\Lang;
use App\Modules\Notifications\NotificationService;
use App\Modules\Users\RestrictionService;
use App\Modules\Users\UserPresenter;
use App\Repositories\UserRepository;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Random;
use App\Support\Uuid;

/**
 * Teams of exactly 2 or 4 members. Creating/joining teams is always free -
 * this service never touches wallets. Team membership is independent from
 * room seat assignment.
 */
final class TeamService
{
    public function __construct(
        private readonly Database $db,
        private readonly UserRepository $users,
        private readonly RestrictionService $restrictions,
        private readonly NotificationService $notifications,
        private readonly AuditService $audit,
        private readonly SettingsService $settings,
        private readonly TeamParticipation $participation,
    ) {
    }

    // ---- lookups --------------------------------------------------------------

    public function findByPublicId(string $publicId, bool $forUpdate = false): array
    {
        $t = $this->db->one('SELECT * FROM teams WHERE public_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$publicId]);
        return $t ?? throw ApiException::notFound();
    }

    public function activeMembers(int $teamId): array
    {
        return $this->db->all(
            "SELECT tm.*, u.public_id, u.display_name, u.avatar, u.avatar_frame, u.score FROM team_members tm JOIN users u ON u.id = tm.user_id
             WHERE tm.team_id = ? AND tm.status = 'active' ORDER BY tm.role = 'leader' DESC, tm.id",
            [$teamId]
        );
    }

    public function isMember(int $teamId, int $userId): bool
    {
        return (bool) $this->db->value("SELECT 1 FROM team_members WHERE team_id = ? AND user_id = ? AND status = 'active'", [$teamId, $userId]);
    }

    private function assertActive(array $team): void
    {
        if ($team['status'] !== 'active') {
            throw ApiException::unprocessable('teams.inactive');
        }
    }

    private function assertLeader(array $team, int $userId): void
    {
        if ((int) $team['leader_user_id'] !== $userId) {
            throw ApiException::forbidden('teams.not_leader');
        }
    }

    public function present(array $team, ?int $viewerId = null): array
    {
        $members = $this->activeMembers((int) $team['id']);
        $isMember = $viewerId !== null && in_array($viewerId, array_map(fn ($m) => (int) $m['user_id'], $members), true);
        $leader = $this->users->find((int) $team['leader_user_id']);
        $out = [
            'id' => $team['public_id'],
            'name' => $team['name'],
            'size' => (int) $team['size'],
            'status' => $team['status'],
            'members_count' => count($members),
            'is_full' => count($members) >= (int) $team['size'],
            'leader' => $leader ? UserPresenter::brief($leader) : null,
            'members' => array_map(fn ($m) => [
                'id' => $m['public_id'],
                'display_name' => $m['display_name'],
                'avatar' => $m['avatar'],
                'avatar_frame' => \App\Modules\Users\AvatarFrames::forRow($m),
                'role' => $m['role'],
                'role_label' => Lang::label('team_role', $m['role']),
                'joined_at' => Clock::iso($m['joined_at']),
            ], $members),
            'created_at' => Clock::iso($team['created_at']),
        ];
        if ($isMember) {
            $out['invite_code'] = $team['invite_code'];
            $out['is_leader'] = (int) $team['leader_user_id'] === $viewerId;
        }
        return $out;
    }

    public function mine(int $userId): array
    {
        $teams = $this->db->all(
            "SELECT t.* FROM teams t JOIN team_members tm ON tm.team_id = t.id
             WHERE tm.user_id = ? AND tm.status = 'active' AND t.status = 'active' ORDER BY t.id DESC",
            [$userId]
        );
        return array_map(fn ($t) => $this->present($t, $userId), $teams);
    }

    // ---- creation & membership ---------------------------------------------

    private function newInviteCode(): string
    {
        for ($i = 0; $i < 20; $i++) {
            $code = strtoupper(Random::string(8, 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'));
            if (!$this->db->value('SELECT 1 FROM teams WHERE invite_code = ?', [$code])) {
                return $code;
            }
        }
        throw new \RuntimeException('invite code allocation failed');
    }

    public function create(int $userId, string $name, int $size): array
    {
        $this->restrictions->assertAllowed($userId, 'create_teams');
        $max = $this->settings->int('teams.max_active_teams_per_user');
        return $this->db->transaction(function () use ($userId, $name, $size, $max) {
            $this->db->one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            $count = (int) $this->db->value(
                "SELECT COUNT(*) FROM team_members tm JOIN teams t ON t.id = tm.team_id WHERE tm.user_id = ? AND tm.status = 'active' AND t.status = 'active'",
                [$userId]
            );
            if ($max > 0 && $count >= $max) {
                // One active team per user: deleting or leaving the current team frees the slot.
                if ($max === 1) {
                    throw ApiException::unprocessable('teams.active_team_exists');
                }
                throw ApiException::unprocessable('validation.max', ['field' => Lang::field('team_id'), 'max' => $max]);
            }
            $now = Clock::db();
            try {
                $teamId = $this->db->insert('teams', [
                    'public_id' => Uuid::v4(),
                    'name' => $name,
                    'size' => $size,
                    'invite_code' => $this->newInviteCode(),
                    'leader_user_id' => $userId,
                    'status' => 'active',
                    'active_flag' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\PDOException $e) {
                if (Database::isDuplicateKey($e)) {
                    throw ApiException::conflict('teams.name_taken');
                }
                throw $e;
            }
            $this->db->insert('team_members', ['team_id' => $teamId, 'user_id' => $userId, 'role' => 'leader', 'status' => 'active', 'active_flag' => 1, 'joined_at' => $now]);
            $this->audit->log('teams.created', 'team', $teamId, null, ['name' => $name, 'size' => $size]);
            return $this->present($this->db->one('SELECT * FROM teams WHERE id = ?', [$teamId]), $userId);
        });
    }

    public function requestJoin(int $userId, string $inviteCode): array
    {
        $this->restrictions->assertAllowed($userId, 'join_teams');
        $team = $this->db->one("SELECT * FROM teams WHERE invite_code = ? AND status = 'active'", [strtoupper(trim($inviteCode))]);
        if (!$team) {
            throw ApiException::unprocessable('teams.invite_code_invalid');
        }
        if ($this->isMember((int) $team['id'], $userId)) {
            throw ApiException::conflict('teams.already_member');
        }
        if (count($this->activeMembers((int) $team['id'])) >= (int) $team['size']) {
            throw ApiException::unprocessable('teams.team_full');
        }
        try {
            $id = $this->db->insert('team_join_requests', ['team_id' => $team['id'], 'user_id' => $userId, 'status' => 'pending', 'pending_flag' => 1, 'created_at' => Clock::db()]);
        } catch (\PDOException $e) {
            if (Database::isDuplicateKey($e)) {
                throw ApiException::conflict('teams.request_pending');
            }
            throw $e;
        }
        $user = $this->users->find($userId);
        $this->notifications->notifyUser((int) $team['leader_user_id'], 'team_join_request', ['user' => $user['display_name'], 'team' => $team['name']], 'team', $team['public_id'], ['request_id' => $id]);
        $this->audit->log('teams.join_requested', 'team', $team['id'], null, ['request_id' => $id]);
        return ['request_id' => $id, 'team' => ['id' => $team['public_id'], 'name' => $team['name']], 'status' => 'pending'];
    }

    public function joinRequests(string $teamPublicId, int $leaderId): array
    {
        $team = $this->findByPublicId($teamPublicId);
        $this->assertLeader($team, $leaderId);
        $rows = $this->db->all(
            "SELECT r.*, u.public_id upid, u.display_name, u.avatar, u.avatar_frame, u.score u_score FROM team_join_requests r JOIN users u ON u.id = r.user_id
             WHERE r.team_id = ? AND r.status = 'pending' ORDER BY r.id",
            [$team['id']]
        );
        return array_map(fn ($r) => [
            'id' => (int) $r['id'],
            'user' => ['id' => $r['upid'], 'display_name' => $r['display_name'], 'avatar' => $r['avatar'], 'avatar_frame' => \App\Modules\Users\AvatarFrames::effective($r['avatar_frame'], (int) $r['u_score'])],
            'status' => $r['status'],
            'created_at' => Clock::iso($r['created_at']),
        ], $rows);
    }

    public function decideJoin(string $teamPublicId, int $requestId, int $leaderId, bool $approve): array
    {
        $result = $this->db->transaction(function () use ($teamPublicId, $requestId, $leaderId, $approve) {
            $team = $this->findByPublicId($teamPublicId, true);
            $this->assertActive($team);
            $this->assertLeader($team, $leaderId);
            $req = $this->db->one("SELECT * FROM team_join_requests WHERE id = ? AND team_id = ? FOR UPDATE", [$requestId, $team['id']]);
            if (!$req || $req['status'] !== 'pending') {
                throw ApiException::notFound();
            }
            if ($approve) {
                if (count($this->activeMembers((int) $team['id'])) >= (int) $team['size']) {
                    throw ApiException::unprocessable('teams.team_full');
                }
                $this->restrictions->assertAllowed((int) $req['user_id'], 'join_teams');
                if (!$this->isMember((int) $team['id'], (int) $req['user_id'])) {
                    $this->db->insert('team_members', ['team_id' => $team['id'], 'user_id' => $req['user_id'], 'role' => 'member', 'status' => 'active', 'active_flag' => 1, 'joined_at' => Clock::db()]);
                }
            }
            $this->db->update('team_join_requests', [
                'status' => $approve ? 'approved' : 'rejected',
                'pending_flag' => null,
                'decided_by' => $leaderId,
                'decided_at' => Clock::db(),
            ], 'id = ?', [$requestId]);
            $this->audit->log($approve ? 'teams.join_approved' : 'teams.join_rejected', 'team', $team['id'], null, ['request_id' => $requestId, 'user_id' => (int) $req['user_id']]);
            return [$team, (int) $req['user_id']];
        });
        [$team, $uid] = $result;
        $this->notifications->notifyUser($uid, $approve ? 'team_join_approved' : 'team_join_rejected', ['team' => $team['name']], 'team', $team['public_id']);
        return $this->present($this->db->one('SELECT * FROM teams WHERE id = ?', [$team['id']]), $leaderId);
    }

    public function regenerateInviteCode(string $teamPublicId, int $leaderId): array
    {
        $team = $this->findByPublicId($teamPublicId);
        $this->assertActive($team);
        $this->assertLeader($team, $leaderId);
        $this->db->update('teams', ['invite_code' => $this->newInviteCode(), 'updated_at' => Clock::db()], 'id = ?', [$team['id']]);
        $this->audit->log('teams.invite_code_regenerated', 'team', $team['id']);
        return $this->present($this->findByPublicId($teamPublicId), $leaderId);
    }

    public function transferLeader(string $teamPublicId, int $leaderId, string $newLeaderPublicId): array
    {
        $new = $this->users->findByPublicId($newLeaderPublicId) ?? throw ApiException::notFound();
        $team = $this->db->transaction(function () use ($teamPublicId, $leaderId, $new) {
            $team = $this->findByPublicId($teamPublicId, true);
            $this->assertActive($team);
            $this->assertLeader($team, $leaderId);
            if ((int) $new['id'] === $leaderId || !$this->isMember((int) $team['id'], (int) $new['id'])) {
                throw ApiException::unprocessable('teams.not_member');
            }
            $this->db->run("UPDATE team_members SET role = 'member' WHERE team_id = ? AND user_id = ? AND status = 'active'", [$team['id'], $leaderId]);
            $this->db->run("UPDATE team_members SET role = 'leader' WHERE team_id = ? AND user_id = ? AND status = 'active'", [$team['id'], $new['id']]);
            $this->db->update('teams', ['leader_user_id' => $new['id'], 'updated_at' => Clock::db()], 'id = ?', [$team['id']]);
            $this->audit->log('teams.leader_transferred', 'team', $team['id'], ['leader_user_id' => $leaderId], ['leader_user_id' => (int) $new['id']]);
            return $team;
        });
        $this->notifications->notifyUser((int) $new['id'], 'team_leader_transferred', ['team' => $team['name']], 'team', $team['public_id']);
        return $this->present($this->findByPublicId($teamPublicId), $leaderId);
    }

    private function endMembership(int $teamId, int $userId, string $status): void
    {
        $this->db->run(
            "UPDATE team_members SET status = ?, active_flag = NULL, left_at = ? WHERE team_id = ? AND user_id = ? AND status = 'active'",
            [$status, Clock::db(), $teamId, $userId]
        );
    }

    public function removeMember(string $teamPublicId, int $leaderId, string $memberPublicId): array
    {
        $member = $this->users->findByPublicId($memberPublicId) ?? throw ApiException::notFound();
        $team = $this->db->transaction(function () use ($teamPublicId, $leaderId, $member) {
            $team = $this->findByPublicId($teamPublicId, true);
            $this->assertActive($team);
            $this->assertLeader($team, $leaderId);
            if ((int) $member['id'] === $leaderId) {
                throw ApiException::unprocessable('teams.cannot_remove_self');
            }
            if (!$this->isMember((int) $team['id'], (int) $member['id'])) {
                throw ApiException::unprocessable('teams.not_member');
            }
            if ($this->participation->memberHasActive((int) $team['id'], (int) $member['id'])) {
                throw ApiException::conflict('teams.active_room_participation');
            }
            $this->endMembership((int) $team['id'], (int) $member['id'], 'removed');
            $this->audit->log('teams.member_removed', 'team', $team['id'], null, ['user_id' => (int) $member['id']]);
            return $team;
        });
        $this->notifications->notifyUser((int) $member['id'], 'team_member_removed', ['team' => $team['name']], 'team', $team['public_id']);
        return $this->present($this->findByPublicId($teamPublicId), $leaderId);
    }

    /** Member leaves; blocked during active participation; post-match policy configurable. */
    public function leave(string $teamPublicId, int $userId): array
    {
        return $this->db->transaction(function () use ($teamPublicId, $userId) {
            $team = $this->findByPublicId($teamPublicId, true);
            $this->assertActive($team);
            if (!$this->isMember((int) $team['id'], $userId)) {
                throw ApiException::unprocessable('teams.not_member');
            }
            if ((int) $team['leader_user_id'] === $userId) {
                throw ApiException::unprocessable('teams.leader_cannot_leave');
            }
            if ($this->participation->memberHasActive((int) $team['id'], $userId)) {
                throw ApiException::conflict('teams.active_room_participation');
            }
            $policy = $this->settings->get('teams.post_match_leave_policy', 'immediate');
            $hadParticipation = (bool) $this->db->value("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'room_registrations'")
                && (bool) $this->db->value('SELECT 1 FROM room_registrations WHERE team_id = ? AND user_id = ? LIMIT 1', [$team['id'], $userId]);
            if ($policy === 'leader_approval' && $hadParticipation) {
                try {
                    $id = $this->db->insert('team_leave_requests', ['team_id' => $team['id'], 'user_id' => $userId, 'status' => 'pending', 'pending_flag' => 1, 'created_at' => Clock::db()]);
                } catch (\PDOException $e) {
                    if (Database::isDuplicateKey($e)) {
                        throw ApiException::conflict('teams.request_pending');
                    }
                    throw $e;
                }
                $user = $this->users->find($userId);
                $this->notifications->notifyUser((int) $team['leader_user_id'], 'team_leave_request', ['user' => $user['display_name'], 'team' => $team['name']], 'team', $team['public_id']);
                $this->audit->log('teams.leave_requested', 'team', $team['id'], null, ['request_id' => $id]);
                return ['status' => 'pending', 'request_id' => $id, 'message_key' => 'teams.leave_requested'];
            }
            $this->endMembership((int) $team['id'], $userId, 'left');
            $this->audit->log('teams.member_left', 'team', $team['id'], null, ['user_id' => $userId]);
            return ['status' => 'left', 'message_key' => 'teams.left'];
        });
    }

    public function leaveRequests(string $teamPublicId, int $leaderId): array
    {
        $team = $this->findByPublicId($teamPublicId);
        $this->assertLeader($team, $leaderId);
        $rows = $this->db->all("SELECT r.*, u.public_id upid, u.display_name FROM team_leave_requests r JOIN users u ON u.id = r.user_id WHERE r.team_id = ? AND r.status = 'pending'", [$team['id']]);
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'user' => ['id' => $r['upid'], 'display_name' => $r['display_name']], 'created_at' => Clock::iso($r['created_at'])], $rows);
    }

    public function decideLeave(string $teamPublicId, int $requestId, int $leaderId, bool $approve): void
    {
        $this->db->transaction(function () use ($teamPublicId, $requestId, $leaderId, $approve) {
            $team = $this->findByPublicId($teamPublicId, true);
            $this->assertLeader($team, $leaderId);
            $req = $this->db->one("SELECT * FROM team_leave_requests WHERE id = ? AND team_id = ? AND status = 'pending' FOR UPDATE", [$requestId, $team['id']]);
            if (!$req) {
                throw ApiException::notFound();
            }
            if ($approve) {
                if ($this->participation->memberHasActive((int) $team['id'], (int) $req['user_id'])) {
                    throw ApiException::conflict('teams.active_room_participation');
                }
                $this->endMembership((int) $team['id'], (int) $req['user_id'], 'left');
            }
            $this->db->update('team_leave_requests', ['status' => $approve ? 'approved' : 'rejected', 'pending_flag' => null, 'decided_by' => $leaderId, 'decided_at' => Clock::db()], 'id = ?', [$requestId]);
            $this->audit->log($approve ? 'teams.leave_approved' : 'teams.leave_rejected', 'team', $team['id'], null, ['request_id' => $requestId]);
        });
    }

    /** Leader soft-deletes the team after explicit confirmation (typing the team name). */
    public function delete(string $teamPublicId, int $leaderId, string $confirmName): void
    {
        $team = $this->db->transaction(function () use ($teamPublicId, $leaderId, $confirmName) {
            $team = $this->findByPublicId($teamPublicId, true);
            $this->assertActive($team);
            $this->assertLeader($team, $leaderId);
            if (!hash_equals($team['name'], trim($confirmName))) {
                throw ApiException::unprocessable('teams.delete_confirmation');
            }
            if ($this->participation->teamHasActive((int) $team['id'])) {
                throw ApiException::conflict('teams.active_room_participation');
            }
            $members = $this->activeMembers((int) $team['id']);
            $this->db->update('teams', ['status' => 'deleted', 'active_flag' => null, 'deleted_at' => Clock::db(), 'deleted_by' => $leaderId, 'updated_at' => Clock::db()], 'id = ?', [$team['id']]);
            $this->db->run("UPDATE team_members SET status = 'team_deleted', active_flag = NULL, left_at = ? WHERE team_id = ? AND status = 'active'", [Clock::db(), $team['id']]);
            $this->db->run("UPDATE team_join_requests SET status = 'cancelled', pending_flag = NULL WHERE team_id = ? AND status = 'pending'", [$team['id']]);
            $this->db->run("UPDATE team_leave_requests SET status = 'cancelled', pending_flag = NULL WHERE team_id = ? AND status = 'pending'", [$team['id']]);
            $this->audit->log('teams.deleted', 'team', $team['id'], ['name' => $team['name']], ['status' => 'deleted']);
            $team['_members'] = $members;
            return $team;
        });
        foreach ($team['_members'] as $m) {
            if ((int) $m['user_id'] !== $leaderId) {
                $this->notifications->notifyUser((int) $m['user_id'], 'team_deleted', ['team' => $team['name']], 'team', $team['public_id']);
            }
        }
    }
}
