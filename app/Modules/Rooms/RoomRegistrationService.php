<?php

declare(strict_types=1);

namespace App\Modules\Rooms;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Container;
use App\Core\Database;
use App\Modules\Notifications\NotificationService;
use App\Modules\Sessions\TokenService;
use App\Modules\Users\RestrictionService;
use App\Repositories\RoomRepository;
use App\Repositories\UserRepository;
use App\Services\AuditService;
use App\Support\Money;

/**
 * The single room-registration engine used by solo entry, team registration,
 * leader invitations and direct invitations. It owns capacity, restrictions,
 * payment (exactly one entry-fee debit per registration), and seat assignment.
 *
 * Concurrency: every mutation locks the room row first (SELECT ... FOR UPDATE),
 * then the wallet, then seat rows - a deterministic lock order. Seats are
 * claimed with conditional UPDATEs and protected by UNIQUE(room_id, user_id)
 * and UNIQUE(room_id, slot, seat); registrations by UNIQUE(room_id, user_id, active_flag).
 */
final class RoomRegistrationService
{
    public function __construct(
        private readonly Database $db,
        private readonly RoomRepository $rooms,
        private readonly UserRepository $users,
        private readonly RestrictionService $restrictions,
        private readonly TokenService $tokens,
        private readonly AuditService $audit,
        private readonly NotificationService $notifications,
        private readonly RoomService $roomService,
        private readonly Container $container,
    ) {
    }

    private function ledger(): \App\Modules\Wallet\LedgerService
    {
        return $this->container->get(\App\Modules\Wallet\LedgerService::class);
    }

    /**
     * Register one user. Must be called inside a transaction that already holds
     * (or will take here) the room lock. Returns the registration row.
     * @param array{source:string, team_id?:?int, slot_number?:?int, seat_number?:?int, invitation_id?:?int} $ctx
     */
    public function registerLocked(array $room, int $userId, array $ctx): array
    {
        if ($room['status'] === 'full') {
            throw new ApiException('rooms.room_full', 409, [], [], 'room_full');
        }
        if ($room['status'] !== 'open') {
            throw ApiException::unprocessable('rooms.registration_closed', [], 'registration_closed');
        }
        if ($room['registration_deadline'] !== null && $room['registration_deadline'] <= Clock::db()) {
            throw ApiException::unprocessable('rooms.registration_closed', [], 'registration_closed');
        }
        $user = $this->users->find($userId) ?? throw ApiException::notFound();
        try {
            $this->tokens->assertAccountUsable('user', $user);
        } catch (ApiException) {
            throw new ApiException('errors.account_inactive', 403, [], [], 'account_inactive');
        }
        $this->restrictions->assertAllowed($userId, 'join_rooms');
        if ($room['kind'] === 'tournament') {
            $this->restrictions->assertAllowed($userId, 'enter_tournaments');
        }
        if ($this->rooms->activeRegistration((int) $room['id'], $userId)) {
            throw new ApiException('rooms.already_registered', 409, [], [], 'already_registered');
        }
        if ((int) $room['registered_count'] >= (int) $room['player_capacity']) {
            throw new ApiException('rooms.room_full', 409, [], [], 'room_full');
        }

        // Seat selection (random within the constraint).
        $slot = $ctx['slot_number'] ?? null;
        $seatNo = $ctx['seat_number'] ?? null;
        if ($slot !== null && ($slot < 1 || $slot > (int) $room['slot_count'])) {
            throw new ApiException('rooms.seat_invalid', 422, [], [], 'seat_invalid');
        }
        if ($slot !== null && $seatNo !== null) {
            $seat = $this->db->one('SELECT * FROM room_slots WHERE room_id = ? AND slot_number = ? AND seat_number = ? FOR UPDATE', [$room['id'], $slot, $seatNo]);
            if (!$seat) {
                throw new ApiException('rooms.seat_invalid', 422, [], [], 'seat_invalid');
            }
            if ($seat['user_id'] !== null) {
                throw new ApiException('rooms.seat_taken', 409, [], [], 'seat_taken');
            }
        } else {
            $sql = 'SELECT * FROM room_slots WHERE room_id = ? AND user_id IS NULL' . ($slot !== null ? ' AND slot_number = ?' : '') . ' FOR UPDATE';
            $free = $this->db->all($sql, $slot !== null ? [$room['id'], $slot] : [$room['id']]);
            if (!$free) {
                throw $slot !== null ? new ApiException('rooms.slot_full', 409, [], [], 'slot_full') : new ApiException('rooms.room_full', 409, [], [], 'room_full');
            }
            $seat = $free[random_int(0, count($free) - 1)];
        }

        $now = Clock::db();
        $fee = (int) $room['entry_fee'];
        $platformFee = $room['is_paid'] ? Money::bps($fee, (int) $room['platform_fee_bps']) : 0;
        $regId = $this->db->insert('room_registrations', [
            'room_id' => $room['id'],
            'user_id' => $userId,
            'team_id' => $ctx['team_id'] ?? null,
            'source' => $ctx['source'],
            'invitation_id' => $ctx['invitation_id'] ?? null,
            'status' => 'registered',
            'active_flag' => 1,
            'entry_fee_paid' => $room['is_paid'] ? $fee : 0,
            'platform_fee_paid' => $platformFee,
            'registered_at' => $now,
        ]);

        if ($room['is_paid']) {
            // Exactly one debit per registration; the idempotency key is unique per registration row.
            $journalId = $this->ledger()->post('room_entry_fee', [
                ['account' => 'user_available', 'account_id' => $userId, 'amount' => -$fee, 'entry_type' => 'room_entry_fee'],
                ['account' => 'room_pool', 'account_id' => (int) $room['id'], 'amount' => $fee - $platformFee, 'entry_type' => 'room_entry_fee'],
                ['account' => 'platform_revenue', 'account_id' => 0, 'amount' => $platformFee, 'entry_type' => 'platform_fee'],
            ], [
                'reference_type' => 'room_registration',
                'reference_id' => $regId,
                'idempotency_key' => 'room-entry:' . $regId,
                'description_key' => 'wallet.desc.room_entry_fee',
                'description_params' => ['room' => RoomPresenter::displayName($room)],
            ]);
            $this->db->update('room_registrations', ['entry_journal_id' => $journalId], 'id = ?', [$regId]);
        }

        $claimed = $this->db->run(
            'UPDATE room_slots SET user_id = ?, registration_id = ?, updated_at = ? WHERE id = ? AND user_id IS NULL',
            [$userId, $regId, $now, $seat['id']]
        )->rowCount();
        if ($claimed !== 1) {
            throw new ApiException('rooms.seat_taken', 409, [], [], 'seat_taken');
        }
        $newCount = (int) $room['registered_count'] + 1;
        $this->db->update('rooms', [
            'registered_count' => $newCount,
            'paid_entries_total' => (int) $room['paid_entries_total'] + ($room['is_paid'] ? $fee : 0),
            'platform_fee_total' => (int) $room['platform_fee_total'] + $platformFee,
            'first_registration_at' => $room['first_registration_at'] ?? $now,
            'updated_at' => $now,
        ], 'id = ?', [$room['id']]);
        if ($newCount >= (int) $room['player_capacity']) {
            $fresh = $this->rooms->find((int) $room['id']);
            $this->roomService->transition($fresh, 'full', 'system', null, 'capacity_reached');
        }
        $this->audit->log('rooms.registered', 'room', $room['id'], null, [
            'user_id' => $userId, 'registration_id' => $regId, 'source' => $ctx['source'], 'team_id' => $ctx['team_id'] ?? null,
            'slot' => (int) $seat['slot_number'], 'seat' => (int) $seat['seat_number'], 'fee' => $room['is_paid'] ? $fee : 0,
        ]);
        return $this->db->one('SELECT * FROM room_registrations WHERE id = ?', [$regId]) + ['slot_number' => (int) $seat['slot_number'], 'seat_number' => (int) $seat['seat_number']];
    }

    /** Solo entry by the user. */
    public function registerSolo(int $userId, string $roomPublicId, ?int $slot, ?int $seat): array
    {
        [$room, $reg] = $this->db->transaction(function () use ($userId, $roomPublicId, $slot, $seat) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            if ($room['status'] === 'draft') {
                throw ApiException::notFound('rooms.not_found');
            }
            return [$room, $this->registerLocked($room, $userId, ['source' => 'solo', 'slot_number' => $slot, 'seat_number' => $seat])];
        });
        $this->notifications->notifyUser($userId, 'room_registered', ['room' => RoomPresenter::displayName($room)], 'room', $room['public_id']);
        return $this->presentRegistration($reg);
    }

    public function presentRegistration(array $reg): array
    {
        return [
            'registration_id' => (int) $reg['id'],
            'status' => $reg['status'],
            'entry_fee_paid' => (int) $reg['entry_fee_paid'],
            'slot_number' => $reg['slot_number'] ?? null,
            'seat_number' => $reg['seat_number'] ?? null,
            'registered_at' => Clock::iso($reg['registered_at']),
        ];
    }

    /**
     * Refund (part of) a registration and release its seat. Caller holds the room lock.
     * Refund amount R = floor(fee * bps / 10000); platform-fee reversal = floor(platformFee * bps / 10000).
     */
    public function refundAndRelease(array $room, array $reg, int $refundBps, string $newStatus, string $reason, bool $releaseSeat = true): int
    {
        $refund = 0;
        $journalId = null;
        if ((int) $reg['entry_fee_paid'] > 0 && $refundBps > 0) {
            $refund = Money::bps((int) $reg['entry_fee_paid'], $refundBps);
            $feeRev = Money::bps((int) $reg['platform_fee_paid'], $refundBps);
            $journalId = $this->ledger()->post('refund', [
                ['account' => 'user_available', 'account_id' => (int) $reg['user_id'], 'amount' => $refund, 'entry_type' => 'refund'],
                ['account' => 'room_pool', 'account_id' => (int) $room['id'], 'amount' => -($refund - $feeRev), 'entry_type' => 'refund'],
                ['account' => 'platform_revenue', 'account_id' => 0, 'amount' => -$feeRev, 'entry_type' => 'platform_fee_reversal'],
            ], [
                'reference_type' => 'room_registration',
                'reference_id' => (int) $reg['id'],
                'idempotency_key' => 'room-refund:' . $reg['id'],
                'description_key' => 'wallet.desc.refund',
                'description_params' => ['room' => RoomPresenter::displayName($room)],
            ]);
        }
        $n = $this->db->run(
            "UPDATE room_registrations SET status = ?, active_flag = NULL, cancelled_at = ?, cancel_reason = ?, refund_journal_id = ?, refunded_amount = ? WHERE id = ? AND status = 'registered'",
            [$newStatus, Clock::db(), $reason, $journalId, $refund, $reg['id']]
        )->rowCount();
        if ($n !== 1) {
            throw ApiException::conflict('errors.conflict');
        }
        if ($releaseSeat) {
            $this->db->run('UPDATE room_slots SET user_id = NULL, registration_id = NULL, updated_at = ? WHERE registration_id = ?', [Clock::db(), $reg['id']]);
        }
        return $refund;
    }

    /** User cancels own registration before start, if the room policy allows. */
    public function leave(int $userId, string $roomPublicId): array
    {
        [$room, $refund] = $this->db->transaction(function () use ($userId, $roomPublicId) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            $reg = $this->rooms->activeRegistration((int) $room['id'], $userId);
            if (!$reg) {
                throw ApiException::unprocessable('rooms.not_registered');
            }
            $policy = json_decode($room['refund_policy'], true) ?: [];
            $beforeDeadline = $room['registration_deadline'] === null || $room['registration_deadline'] > Clock::db();
            if (empty($policy['leave_allowed']) || !in_array($room['status'], ['open', 'full'], true) || !$beforeDeadline) {
                throw ApiException::unprocessable('rooms.leave_not_allowed');
            }
            $refund = $this->refundAndRelease($room, $reg, (int) ($policy['leave_refund_bps'] ?? 10000), 'cancelled', 'user_left');
            $this->decrementCounts($room, $reg, $refund);
            $this->audit->log('rooms.registration_cancelled', 'room', $room['id'], null, ['user_id' => $userId, 'refund' => $refund]);
            return [$room, $refund];
        });
        return ['refunded_amount' => $refund, 'room_id' => $room['public_id']];
    }

    private function decrementCounts(array $room, array $reg, int $refund): void
    {
        $fresh = $this->rooms->find((int) $room['id']);
        $this->db->run('UPDATE rooms SET registered_count = registered_count - 1, updated_at = ? WHERE id = ?', [Clock::db(), $room['id']]);
        if ($fresh['status'] === 'full') {
            $this->roomService->transition($fresh, 'open', 'system', null, 'seat_released');
        }
    }

    /** Admin removes a participant before the match starts (refund per cancellation policy). */
    public function adminRemove(AuthContext $actor, string $roomPublicId, string $userPublicId, string $reason): array
    {
        $user = $this->users->findByPublicId($userPublicId) ?? throw ApiException::notFound();
        [$room, $refund] = $this->db->transaction(function () use ($actor, $roomPublicId, $user, $reason) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            if (!in_array($room['status'], ['open', 'full', 'locked'], true)) {
                throw ApiException::unprocessable('rooms.movement_locked');
            }
            $reg = $this->rooms->activeRegistration((int) $room['id'], (int) $user['id']) ?? throw ApiException::unprocessable('rooms.not_registered');
            $policy = json_decode($room['refund_policy'], true) ?: [];
            $refund = $this->refundAndRelease($room, $reg, (int) ($policy['cancel_refund_bps'] ?? 10000), 'removed', 'admin_removed');
            $this->decrementCounts($room, $reg, $refund);
            $this->audit->log('rooms.participant_removed', 'room', $room['id'], null, ['user_id' => (int) $user['id'], 'refund' => $refund], ['reason' => $reason]);
            if ($reg['team_id']) {
                $team = $this->db->one('SELECT * FROM teams WHERE id = ?', [$reg['team_id']]);
                if ($team) {
                    $this->notifications->notifyUser((int) $team['leader_user_id'], 'room_member_failed', ['user' => $user['display_name'], 'room' => RoomPresenter::displayName($room), 'reason' => \App\Core\Lang::label('failure_reason', 'admin_removed')], 'room', $room['public_id']);
                }
            }
            return [$room, $refund];
        });
        $this->notifications->notifyUser((int) $user['id'], 'room_removed', ['room' => RoomPresenter::displayName($room)], 'room', $room['public_id']);
        return ['refunded_amount' => $refund];
    }

    /** Move to any free seat (including a seat of another team's slot) before the match starts. */
    public function move(int $userId, string $roomPublicId, int $slot, int $seatNo): array
    {
        return $this->db->transaction(function () use ($userId, $roomPublicId, $slot, $seatNo) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            if (!in_array($room['status'], ['open', 'full', 'locked'], true)) {
                throw ApiException::unprocessable('rooms.movement_locked');
            }
            $reg = $this->rooms->activeRegistration((int) $room['id'], $userId) ?? throw ApiException::unprocessable('rooms.not_registered');
            $target = $this->db->one('SELECT * FROM room_slots WHERE room_id = ? AND slot_number = ? AND seat_number = ? FOR UPDATE', [$room['id'], $slot, $seatNo]);
            if (!$target) {
                throw new ApiException('rooms.seat_invalid', 422, [], [], 'seat_invalid');
            }
            if ((int) ($target['user_id'] ?? 0) === $userId) {
                return ['slot_number' => $slot, 'seat_number' => $seatNo];
            }
            if ($target['user_id'] !== null) {
                throw new ApiException('rooms.seat_taken', 409, [], [], 'seat_taken');
            }
            $old = $this->db->one('SELECT * FROM room_slots WHERE room_id = ? AND user_id = ? FOR UPDATE', [$room['id'], $userId]);
            $now = Clock::db();
            $this->db->run('UPDATE room_slots SET user_id = NULL, registration_id = NULL, updated_at = ? WHERE id = ?', [$now, $old['id']]);
            $n = $this->db->run('UPDATE room_slots SET user_id = ?, registration_id = ?, updated_at = ? WHERE id = ? AND user_id IS NULL', [$userId, $reg['id'], $now, $target['id']])->rowCount();
            if ($n !== 1) {
                throw new ApiException('rooms.seat_taken', 409, [], [], 'seat_taken');
            }
            $this->audit->log('rooms.seat_changed', 'room', $room['id'], ['slot' => (int) $old['slot_number'], 'seat' => (int) $old['seat_number']], ['slot' => $slot, 'seat' => $seatNo], ['user_id' => $userId]);
            return ['slot_number' => $slot, 'seat_number' => $seatNo];
        });
    }

    /** Cancel a room: apply cancellation refund policy to every active registration. */
    public function cancelRoom(AuthContext $actor, string $roomPublicId, string $reason): array
    {
        [$room, $refunds, $users] = $this->db->transaction(function () use ($actor, $roomPublicId, $reason) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            if ($room['status'] === 'cancelled') {
                return [$room, 0, []];
            }
            $policy = json_decode($room['refund_policy'], true) ?: [];
            $bps = (int) ($policy['cancel_refund_bps'] ?? 10000);
            $regs = $this->rooms->activeRegistrations((int) $room['id']);
            // Deterministic lock order for wallets: ascending user id.
            usort($regs, fn ($a, $b) => (int) $a['user_id'] <=> (int) $b['user_id']);
            $total = 0;
            foreach ($regs as $reg) {
                $total += $this->refundAndRelease($room, $reg, $bps, 'refunded', 'room_cancelled', false);
            }
            $this->roomService->transition($room, 'cancelled', $actor->type, $actor->id, $reason, ['cancelled_at' => Clock::db(), 'cancel_reason' => $reason]);
            return [$room, $total, array_map(fn ($r) => (int) $r['user_id'], $regs)];
        });
        $name = RoomPresenter::displayName($room);
        foreach ($users as $uid) {
            $this->notifications->notifyUser($uid, 'room_cancelled', ['room' => $name], 'room', $room['public_id']);
        }
        return ['room' => RoomPresenter::present($this->rooms->find((int) $room['id']), true), 'refunded_total' => $refunds, 'refunded_registrations' => count($users)];
    }
}
