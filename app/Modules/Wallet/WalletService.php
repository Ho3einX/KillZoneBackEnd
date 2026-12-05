<?php

declare(strict_types=1);

namespace App\Modules\Wallet;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Core\Lang;
use App\Services\AuditService;
use App\Support\Paginator;

final class WalletService
{
    public function __construct(
        private readonly Database $db,
        private readonly LedgerService $ledger,
        private readonly AuditService $audit,
    ) {
    }

    public function balance(int $userId): array
    {
        $this->ledger->ensureWallet($userId);
        $w = $this->db->one('SELECT * FROM wallets WHERE user_id = ?', [$userId]);
        return [
            'available' => (int) $w['available'],
            'reserved' => (int) $w['reserved'],
            'total' => (int) $w['available'] + (int) $w['reserved'],
            'currency' => 'toman',
            'updated_at' => Clock::iso($w['updated_at']),
        ];
    }

    /** User-facing transaction history (safe descriptions only). */
    public function history(int $userId, ?string $type, int $page, int $perPage): array
    {
        $where = "le.account_type IN ('user_available','user_reserved') AND le.account_id = ?";
        $p = [$userId];
        if ($type) {
            $where .= ' AND j.type = ?';
            $p[] = $type;
        }
        $select = "SELECT le.*, j.public_id jpid, j.type jtype, j.description_key, j.description_params, j.reference_type, j.reference_id
                   FROM ledger_entries le JOIN journals j ON j.id = le.journal_id WHERE $where";
        $count = "SELECT COUNT(*) FROM ledger_entries le JOIN journals j ON j.id = le.journal_id WHERE $where";
        return Paginator::paginate($this->db, $select, $count, $p, 'le.id DESC', $page, $perPage, [self::class, 'presentEntry']);
    }

    public static function presentEntry(array $e): array
    {
        $params = $e['description_params'] ? (json_decode($e['description_params'], true) ?: []) : [];
        return [
            'id' => (int) $e['id'],
            'transaction_id' => $e['jpid'],
            'type' => $e['jtype'],
            'type_label' => Lang::label('ledger_type', $e['jtype']),
            'bucket' => $e['account_type'] === 'user_available' ? 'available' : 'reserved',
            'amount' => (int) $e['amount'],
            'direction' => (int) $e['amount'] >= 0 ? 'credit' : 'debit',
            'balance_after' => $e['balance_after'] !== null ? (int) $e['balance_after'] : null,
            'status' => 'completed',
            'reference' => $e['reference_type'] ? ['type' => $e['reference_type'], 'id' => $e['reference_id']] : null,
            'description' => $e['description_key'] ? Lang::get($e['description_key'], $params) : Lang::label('ledger_type', $e['jtype']),
            'created_at' => Clock::iso($e['created_at']),
        ];
    }

    /** Admin correction: always a new balanced journal against the adjustment account. */
    public function adjust(AuthContext $actor, int $userId, int $amount, string $reason, string $idempotencyKey): array
    {
        if ($amount === 0) {
            throw \App\Core\ValidationException::field('amount', 'validation.min', ['min' => 1]);
        }
        $jid = $this->ledger->post('admin_adjustment', [
            ['account' => 'user_available', 'account_id' => $userId, 'amount' => $amount, 'entry_type' => 'admin_adjustment'],
            ['account' => 'adjustment', 'account_id' => 0, 'amount' => -$amount, 'entry_type' => 'admin_adjustment'],
        ], [
            'reference_type' => 'user',
            'reference_id' => $userId,
            'idempotency_key' => 'adjust:' . $actor->id . ':' . $idempotencyKey,
            'description_key' => 'wallet.desc.admin_adjustment',
            'memo' => $reason,
        ]);
        $this->audit->log('wallet.admin_adjustment', 'user', $userId, null, ['amount' => $amount, 'journal_id' => $jid], ['reason' => $reason]);
        return $this->balance($userId) + ['journal_id' => $jid];
    }

    /** Reconcile every wallet against its ledger entries and check global double-entry balance. */
    public function reconcile(): array
    {
        $mismatches = $this->db->all(
            "SELECT w.user_id, w.available, w.reserved,
                    COALESCE(SUM(CASE WHEN le.account_type = 'user_available' THEN le.amount END), 0) AS ledger_available,
                    COALESCE(SUM(CASE WHEN le.account_type = 'user_reserved' THEN le.amount END), 0) AS ledger_reserved
             FROM wallets w
             LEFT JOIN ledger_entries le ON le.account_id = w.user_id AND le.account_type IN ('user_available','user_reserved')
             GROUP BY w.user_id, w.available, w.reserved
             HAVING w.available <> ledger_available OR w.reserved <> ledger_reserved"
        );
        $unbalanced = $this->db->column('SELECT journal_id FROM ledger_entries GROUP BY journal_id HAVING SUM(amount) <> 0');
        return [
            'ok' => !$mismatches && !$unbalanced,
            'wallet_mismatches' => array_map(fn ($m) => [
                'user_id' => (int) $m['user_id'],
                'available' => (int) $m['available'], 'ledger_available' => (int) $m['ledger_available'],
                'reserved' => (int) $m['reserved'], 'ledger_reserved' => (int) $m['ledger_reserved'],
            ], $mismatches),
            'unbalanced_journals' => array_map('intval', $unbalanced),
            'checked_at' => Clock::now()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** Owner financial report (aggregate, integer amounts). */
    public function report(?string $from, ?string $to): array
    {
        $range = '';
        $p = [];
        if ($from) {
            $range .= ' AND le.created_at >= ?';
            $p[] = $from;
        }
        if ($to) {
            $range .= ' AND le.created_at < ?';
            $p[] = $to;
        }
        $sumBy = fn (string $acct, ?string $entryType = null) => (int) $this->db->value(
            'SELECT COALESCE(SUM(le.amount), 0) FROM ledger_entries le WHERE le.account_type = ?' . ($entryType ? ' AND le.entry_type = ?' : '') . $range,
            array_merge([$acct], $entryType ? [$entryType] : [], $p)
        );
        $tableExists = fn (string $t) => (bool) $this->db->value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$t]);
        return [
            'wallet_liabilities' => [
                'available' => (int) $this->db->value('SELECT COALESCE(SUM(available), 0) FROM wallets'),
                'reserved' => (int) $this->db->value('SELECT COALESCE(SUM(reserved), 0) FROM wallets'),
            ],
            'platform_revenue' => [
                'net' => $sumBy('platform_revenue'),
                'fees_collected' => $sumBy('platform_revenue', 'platform_fee'),
                'fees_reversed' => -$sumBy('platform_revenue', 'platform_fee_reversal'),
                'settlement_remainders' => $sumBy('platform_revenue', 'settlement_remainder'),
            ],
            'platform_sponsored_prizes' => -$sumBy('platform_sponsor'),
            'room_pools_outstanding' => (int) $this->db->value("SELECT COALESCE(SUM(amount), 0) FROM ledger_entries WHERE account_type = 'room_pool'"),
            'deposits_approved_total' => -$sumBy('external', 'deposit'),
            'withdrawals_paid_total' => $sumBy('external', 'withdrawal_payout'),
            'admin_adjustments_net' => -$sumBy('adjustment'),
            'pending' => [
                'deposits' => $tableExists('deposits') ? (int) $this->db->value("SELECT COUNT(*) FROM deposits WHERE status = 'pending'") : 0,
                'withdrawals' => $tableExists('withdrawals') ? (int) $this->db->value("SELECT COUNT(*) FROM withdrawals WHERE status IN ('pending','approved','processing')") : 0,
            ],
            'range' => ['from' => Clock::iso($from), 'to' => Clock::iso($to)],
        ];
    }
}
