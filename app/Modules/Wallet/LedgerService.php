<?php

declare(strict_types=1);

namespace App\Modules\Wallet;

use App\Core\Clock;
use App\Core\Database;
use App\Core\RequestContext;
use App\Support\Uuid;

/**
 * Double-entry ledger. Every money movement is a journal whose entries sum to
 * zero. User wallet balances (available / reserved) change ONLY here, in the
 * same transaction as their immutable ledger entries. Integer arithmetic only.
 *
 * Accounts: user_available(user), user_reserved(user), room_pool(room),
 * platform_revenue, platform_sponsor (platform-funded prizes), external (cash
 * in/out: card-to-card deposits and paid withdrawals), adjustment (admin corrections).
 */
final class LedgerService
{
    public const ACCOUNTS = ['user_available', 'user_reserved', 'room_pool', 'platform_revenue', 'platform_sponsor', 'external', 'adjustment'];

    public function __construct(private readonly Database $db, private readonly RequestContext $ctx)
    {
    }

    public function ensureWallet(int $userId): void
    {
        $this->db->run('INSERT IGNORE INTO wallets (user_id, available, reserved, updated_at) VALUES (?, 0, 0, ?)', [$userId, Clock::db()]);
    }

    /** Lock wallets in ascending user-id order (deterministic lock ordering). */
    public function lockWallets(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        sort($userIds);
        $out = [];
        foreach ($userIds as $uid) {
            $this->ensureWallet($uid);
            $out[$uid] = $this->db->one('SELECT * FROM wallets WHERE user_id = ? FOR UPDATE', [$uid]);
        }
        return $out;
    }

    /**
     * @param list<array{account:string, account_id:int, amount:int, entry_type:string}> $entries
     * @param array{reference_type?:string, reference_id?:int|string, idempotency_key?:string, description_key?:string, description_params?:array, reversal_of?:int, memo?:string, actor_type?:string, actor_id?:int} $opts
     * @return int journal id (an existing journal id when the idempotency key was already used)
     */
    public function post(string $type, array $entries, array $opts = []): int
    {
        $sum = 0;
        $clean = [];
        foreach ($entries as $e) {
            if (!in_array($e['account'], self::ACCOUNTS, true) || !is_int($e['amount'])) {
                throw new \InvalidArgumentException('invalid ledger entry');
            }
            if ($e['amount'] === 0) {
                continue;
            }
            $sum += $e['amount'];
            $clean[] = $e;
        }
        if ($sum !== 0) {
            throw new \LogicException('unbalanced journal');
        }

        return $this->db->transaction(function () use ($type, $clean, $opts) {
            $key = $opts['idempotency_key'] ?? null;
            if ($key !== null) {
                $existing = $this->db->value('SELECT id FROM journals WHERE idempotency_key = ?', [$key]);
                if ($existing) {
                    return (int) $existing; // never post twice
                }
            }
            $journalId = $this->db->insert('journals', [
                'public_id' => Uuid::v4(),
                'type' => $type,
                'idempotency_key' => $key,
                'reference_type' => $opts['reference_type'] ?? null,
                'reference_id' => isset($opts['reference_id']) ? (string) $opts['reference_id'] : null,
                'description_key' => $opts['description_key'] ?? null,
                'description_params' => isset($opts['description_params']) ? json_encode($opts['description_params'], JSON_UNESCAPED_UNICODE) : null,
                'reversal_of_journal_id' => $opts['reversal_of'] ?? null,
                'created_by_type' => $opts['actor_type'] ?? $this->ctx->actorType(),
                'created_by_id' => $opts['actor_id'] ?? $this->ctx->actorId(),
                'memo' => isset($opts['memo']) ? mb_substr($opts['memo'], 0, 500) : null,
                'created_at' => Clock::db(),
            ]);

            $userIds = [];
            foreach ($clean as $e) {
                if (in_array($e['account'], ['user_available', 'user_reserved'], true)) {
                    $userIds[] = $e['account_id'];
                }
            }
            $wallets = $this->lockWallets($userIds);
            foreach ($clean as $e) {
                $balanceAfter = null;
                if ($e['account'] === 'user_available' || $e['account'] === 'user_reserved') {
                    $col = $e['account'] === 'user_available' ? 'available' : 'reserved';
                    $uid = (int) $e['account_id'];
                    $new = (int) $wallets[$uid][$col] + $e['amount'];
                    if ($new < 0) {
                        throw new InsufficientFundsException();
                    }
                    $wallets[$uid][$col] = $new;
                    $balanceAfter = $new;
                }
                $this->db->insert('ledger_entries', [
                    'journal_id' => $journalId,
                    'account_type' => $e['account'],
                    'account_id' => (int) $e['account_id'],
                    'amount' => $e['amount'],
                    'entry_type' => $e['entry_type'],
                    'balance_after' => $balanceAfter,
                    'created_at' => Clock::db(),
                ]);
            }
            foreach ($wallets as $uid => $w) {
                $this->db->update('wallets', ['available' => $w['available'], 'reserved' => $w['reserved'], 'updated_at' => Clock::db()], 'user_id = ?', [$uid]);
            }
            return $journalId;
        });
    }

    /** Post an exact mirror-image reversal of a journal (once only: UNIQUE reversal_of_journal_id). */
    public function reverse(int $journalId, string $idempotencyKey, string $descriptionKey, array $params = []): int
    {
        $entries = $this->db->all('SELECT * FROM ledger_entries WHERE journal_id = ? ORDER BY id', [$journalId]);
        $mirror = array_map(fn ($e) => [
            'account' => $e['account_type'],
            'account_id' => (int) $e['account_id'],
            'amount' => -(int) $e['amount'],
            'entry_type' => 'reversal',
        ], $entries);
        $existing = $this->db->value('SELECT id FROM journals WHERE reversal_of_journal_id = ?', [$journalId]);
        if ($existing) {
            return (int) $existing;
        }
        return $this->post('reversal', $mirror, [
            'reference_type' => 'journal',
            'reference_id' => $journalId,
            'idempotency_key' => $idempotencyKey,
            'description_key' => $descriptionKey,
            'description_params' => $params,
            'reversal_of' => $journalId,
        ]);
    }

    public function accountBalance(string $account, int $accountId = 0): int
    {
        return (int) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM ledger_entries WHERE account_type = ? AND account_id = ?', [$account, $accountId]);
    }
}
