<?php

declare(strict_types=1);

namespace App\Modules\Withdrawals;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Core\Lang;
use App\Modules\Notifications\NotificationService;
use App\Modules\Users\RestrictionService;
use App\Modules\Wallet\InsufficientFundsException;
use App\Modules\Wallet\LedgerService;
use App\Repositories\UserRepository;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Card;
use App\Support\Crypto;
use App\Support\Paginator;
use App\Support\Uuid;

/**
 * Withdrawal requests. Two independent rules (configurable):
 *   1) available balance must be >= 5,000 Toman to submit any request;
 *   2) requested amount must be STRICTLY greater than 20,000 Toman.
 * The amount is reserved atomically (available -> reserved) on request;
 * rejection/cancellation releases it; completion pays it out.
 */
final class WithdrawalService
{
    private const TRANSITIONS = [
        'pending' => ['approved', 'rejected', 'cancelled'],
        'approved' => ['processing', 'completed', 'rejected'],
        'processing' => ['completed', 'rejected'],
        'completed' => [],
        'rejected' => [],
        'cancelled' => [],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly LedgerService $ledger,
        private readonly SettingsService $settings,
        private readonly RestrictionService $restrictions,
        private readonly NotificationService $notifications,
        private readonly AuditService $audit,
        private readonly UserRepository $users,
        private readonly Crypto $crypto,
    ) {
    }

    /** @param array{card_number:string, card_holder:string}|null $destination custom destination when policy allows */
    public function request(int $userId, int $amount, ?array $destination): array
    {
        $this->restrictions->assertAllowed($userId, 'request_withdrawals');
        $minBalance = $this->settings->int('wallet.min_withdraw_available_balance');
        $minAmountExclusive = $this->settings->int('wallet.min_withdraw_amount_exclusive');
        $maxAmount = $this->settings->int('wallet.max_withdraw_amount');

        $user = $this->users->find($userId);
        $policy = $this->settings->get('wallet.destination_policy', 'any_card');
        if ($destination !== null && $policy === 'registered_card_only') {
            throw ApiException::unprocessable('withdrawals.destination_policy', [], 'destination_policy');
        }
        if ($destination === null) {
            if (!$user['card_number_enc'] || !$user['card_confirmed_at']) {
                throw ApiException::unprocessable('wallet.no_card', [], 'no_card');
            }
            $dest = ['source' => 'registered', 'enc' => $user['card_number_enc'], 'masked' => $user['card_masked'], 'holder' => $user['card_holder']];
        } else {
            $dest = ['source' => 'custom', 'enc' => $this->crypto->encrypt($destination['card_number']), 'masked' => Card::mask($destination['card_number']), 'holder' => $destination['card_holder']];
        }

        $w = $this->db->transaction(function () use ($userId, $amount, $minBalance, $minAmountExclusive, $maxAmount, $dest) {
            $wallet = $this->ledger->lockWallets([$userId])[$userId];
            $available = (int) $wallet['available'];
            // Rule 1: minimum available balance (checked separately, first).
            if ($available < $minBalance) {
                throw new ApiException('withdrawals.balance_too_low', 422, ['min' => number_format($minBalance)], [], 'balance_too_low');
            }
            // Rule 2: amount strictly greater than the configured minimum.
            if ($amount <= $minAmountExclusive) {
                throw new ApiException('withdrawals.amount_too_low', 422, ['min' => number_format($minAmountExclusive)], ['amount' => [__('withdrawals.amount_too_low', ['min' => number_format($minAmountExclusive)])]], 'amount_too_low');
            }
            if ($amount > $maxAmount) {
                throw \App\Core\ValidationException::field('amount', 'validation.max', ['max' => number_format($maxAmount)]);
            }
            if ($amount > $available) {
                throw new ApiException('withdrawals.insufficient', 422, [], [], 'insufficient_balance');
            }
            $now = Clock::db();
            $id = $this->db->insert('withdrawals', [
                'public_id' => Uuid::v4(),
                'user_id' => $userId,
                'amount' => $amount,
                'status' => 'pending',
                'destination_source' => $dest['source'],
                'destination_card_enc' => $dest['enc'],
                'destination_masked' => $dest['masked'],
                'destination_holder' => $dest['holder'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            try {
                $jid = $this->ledger->post('withdrawal_reservation', [
                    ['account' => 'user_available', 'account_id' => $userId, 'amount' => -$amount, 'entry_type' => 'withdrawal_reservation'],
                    ['account' => 'user_reserved', 'account_id' => $userId, 'amount' => $amount, 'entry_type' => 'withdrawal_reservation'],
                ], ['reference_type' => 'withdrawal', 'reference_id' => $id, 'idempotency_key' => 'wd-reserve:' . $id, 'description_key' => 'wallet.desc.withdrawal_reservation']);
            } catch (InsufficientFundsException) {
                throw new ApiException('withdrawals.insufficient', 422, [], [], 'insufficient_balance');
            }
            $this->db->update('withdrawals', ['reserve_journal_id' => $jid], 'id = ?', [$id]);
            $this->history($id, null, 'pending', 'user', $userId, null);
            $this->audit->log('withdrawals.requested', 'withdrawal', $id, null, ['amount' => $amount, 'destination' => $dest['masked']], [], 'user', $userId);
            return $this->db->one('SELECT * FROM withdrawals WHERE id = ?', [$id]);
        });
        return $this->present($w, false);
    }

    private function history(int $id, ?string $from, string $to, string $actorType, ?int $actorId, ?string $reason): void
    {
        $this->db->insert('withdrawal_status_history', ['withdrawal_id' => $id, 'from_status' => $from, 'to_status' => $to, 'actor_type' => $actorType, 'actor_id' => $actorId, 'reason' => $reason, 'created_at' => Clock::db()]);
    }

    public function present(array $w, bool $staff): array
    {
        $out = [
            'id' => $w['public_id'],
            'amount' => (int) $w['amount'],
            'status' => $w['status'],
            'status_label' => Lang::label('withdrawal_status', $w['status']),
            'destination' => ['masked' => $w['destination_masked'], 'holder' => $w['destination_holder'], 'source' => $w['destination_source']],
            'reason' => $w['reason'],
            'payout_reference' => $w['payout_reference'],
            'created_at' => Clock::iso($w['created_at']),
            'completed_at' => Clock::iso($w['completed_at']),
        ];
        if ($staff) {
            $u = $this->db->one('SELECT public_id, display_name FROM users WHERE id = ?', [$w['user_id']]);
            $out['user'] = ['id' => $u['public_id'], 'display_name' => $u['display_name']];
            $out['reviewed_by'] = $w['reviewed_by'] !== null ? (int) $w['reviewed_by'] : null;
            $out['processed_by'] = $w['processed_by'] !== null ? (int) $w['processed_by'] : null;
            $out['history'] = array_map(fn ($h) => [
                'from' => $h['from_status'], 'to' => $h['to_status'], 'actor_type' => $h['actor_type'], 'actor_id' => $h['actor_id'] !== null ? (int) $h['actor_id'] : null,
                'reason' => $h['reason'], 'at' => Clock::iso($h['created_at']),
            ], $this->db->all('SELECT * FROM withdrawal_status_history WHERE withdrawal_id = ? ORDER BY id', [$w['id']]));
        }
        return $out;
    }

    public function mine(int $userId, int $page, int $perPage): array
    {
        return Paginator::paginate($this->db, 'SELECT * FROM withdrawals WHERE user_id = ?', 'SELECT COUNT(*) FROM withdrawals WHERE user_id = ?', [$userId], 'id DESC', $page, $perPage, fn ($w) => $this->present($w, false));
    }

    public function list(?string $status, int $page, int $perPage): array
    {
        $w = $status ? 'status = ?' : '1=1';
        return Paginator::paginate($this->db, "SELECT * FROM withdrawals WHERE $w", "SELECT COUNT(*) FROM withdrawals WHERE $w", $status ? [$status] : [], 'id DESC', $page, $perPage, fn ($r) => $this->present($r, true));
    }

    public function find(string $publicId): array
    {
        return $this->present($this->db->one('SELECT * FROM withdrawals WHERE public_id = ?', [$publicId]) ?? throw ApiException::notFound(), true);
    }

    /** Full destination card for the payout operator (explicit permission; audited). */
    public function revealDestination(AuthContext $actor, string $publicId): array
    {
        $w = $this->db->one('SELECT * FROM withdrawals WHERE public_id = ?', [$publicId]) ?? throw ApiException::notFound();
        $this->audit->log('withdrawals.destination_revealed', 'withdrawal', $w['id']);
        return ['card_number' => $this->crypto->decrypt($w['destination_card_enc']), 'holder' => $w['destination_holder']];
    }

    public function transition(AuthContext|int $actor, string $publicId, string $to, ?string $reason = null, ?string $payoutRef = null): array
    {
        $isUser = is_int($actor);
        $w = $this->db->transaction(function () use ($actor, $isUser, $publicId, $to, $reason, $payoutRef) {
            $w = $this->db->one('SELECT * FROM withdrawals WHERE public_id = ? FOR UPDATE', [$publicId]) ?? throw ApiException::notFound();
            if ($isUser && ((int) $w['user_id'] !== $actor || $to !== 'cancelled')) {
                throw ApiException::notFound();
            }
            $from = $w['status'];
            if (!in_array($to, self::TRANSITIONS[$from], true)) {
                throw new ApiException('withdrawals.invalid_transition', 409, ['from' => Lang::label('withdrawal_status', $from), 'to' => Lang::label('withdrawal_status', $to)], [], 'invalid_transition');
            }
            $amount = (int) $w['amount'];
            $uid = (int) $w['user_id'];
            $cols = ['status' => $to, 'updated_at' => Clock::db()];
            if (in_array($to, ['rejected', 'cancelled'], true)) {
                $cols['release_journal_id'] = $this->ledger->post('withdrawal_release', [
                    ['account' => 'user_reserved', 'account_id' => $uid, 'amount' => -$amount, 'entry_type' => 'withdrawal_release'],
                    ['account' => 'user_available', 'account_id' => $uid, 'amount' => $amount, 'entry_type' => 'withdrawal_release'],
                ], ['reference_type' => 'withdrawal', 'reference_id' => (int) $w['id'], 'idempotency_key' => 'wd-release:' . $w['id'], 'description_key' => 'wallet.desc.withdrawal_release']);
                $cols['reason'] = $reason;
            }
            if ($to === 'completed') {
                $cols['payout_journal_id'] = $this->ledger->post('withdrawal_payout', [
                    ['account' => 'user_reserved', 'account_id' => $uid, 'amount' => -$amount, 'entry_type' => 'withdrawal_payout'],
                    ['account' => 'external', 'account_id' => 0, 'amount' => $amount, 'entry_type' => 'withdrawal_payout'],
                ], ['reference_type' => 'withdrawal', 'reference_id' => (int) $w['id'], 'idempotency_key' => 'wd-payout:' . $w['id'], 'description_key' => 'wallet.desc.withdrawal_payout']);
                $cols['completed_at'] = Clock::db();
                $cols['payout_reference'] = $payoutRef;
            }
            if (!$isUser) {
                if (in_array($to, ['approved', 'rejected'], true) && $from === 'pending') {
                    $cols['reviewed_by'] = $actor->id;
                    $cols['reviewed_at'] = Clock::db();
                }
                if (in_array($to, ['processing', 'completed'], true)) {
                    $cols['processed_by'] = $actor->id;
                    $cols['processed_at'] = Clock::db();
                }
            }
            $this->db->update('withdrawals', $cols, 'id = ?', [$w['id']]);
            $actorType = $isUser ? 'user' : $actor->type;
            $actorId = $isUser ? $actor : $actor->id;
            $this->history((int) $w['id'], $from, $to, $actorType, $actorId, $reason);
            $this->audit->log('withdrawals.' . $to, 'withdrawal', $w['id'], ['status' => $from], ['status' => $to], ['reason' => $reason], $actorType, $actorId);
            return $this->db->one('SELECT * FROM withdrawals WHERE id = ?', [$w['id']]);
        });
        $this->notifications->notifyUser((int) $w['user_id'], 'withdrawal_status', ['amount' => number_format((int) $w['amount']), 'status' => Lang::label('withdrawal_status', $w['status'])], 'withdrawal', $w['public_id']);
        return $this->present($w, !$isUser);
    }
}
