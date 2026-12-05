<?php

declare(strict_types=1);

namespace App\Modules\Deposits;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Container;
use App\Core\Database;
use App\Core\Lang;
use App\Modules\Notifications\NotificationService;
use App\Modules\Users\RestrictionService;
use App\Modules\Wallet\LedgerService;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Card;
use App\Support\Paginator;
use App\Support\Uuid;

/**
 * Manual card-to-card deposits. The wallet is credited only when a reviewer
 * with deposits.review approves. Duplicate approval is impossible (row lock +
 * status check + unique journal idempotency key); duplicate receipts and
 * transfer references are rejected by unique constraints.
 * NOTE: there is no automatic bank verification; card origin is checked manually.
 */
final class DepositService
{
    public function __construct(
        private readonly Database $db,
        private readonly LedgerService $ledger,
        private readonly SettingsService $settings,
        private readonly RestrictionService $restrictions,
        private readonly NotificationService $notifications,
        private readonly AuditService $audit,
        private readonly Container $container,
    ) {
    }

    public function info(): array
    {
        $cards = array_map(fn ($c) => [
            'bank' => $c['bank'] ?? null,
            'card_number' => $c['card_number'] ?? null,
            'holder' => $c['holder'] ?? null,
        ], (array) $this->settings->get('deposits.destination_cards', []));
        return [
            'method' => 'card_to_card',
            'destination_cards' => $cards,
            'min_amount' => $this->settings->int('deposits.min_amount'),
            'max_amount' => $this->settings->int('deposits.max_amount'),
            'instructions' => Lang::get('deposits.instructions'),
            'automatic_bank_verification' => false,
        ];
    }

    public function create(int $userId, array $v): array
    {
        $this->restrictions->assertAllowed($userId, 'submit_deposits');
        $min = $this->settings->int('deposits.min_amount');
        $max = $this->settings->int('deposits.max_amount');
        if ($v['amount'] < $min || $v['amount'] > $max) {
            throw \App\Core\ValidationException::field('amount', 'deposits.amount_invalid', ['min' => number_format($min), 'max' => number_format($max)]);
        }
        $receiptHash = null;
        if (!empty($v['receipt_file_id']) && class_exists(\App\Modules\Uploads\FileService::class)) {
            $file = $this->container->get(\App\Modules\Uploads\FileService::class)->assertOwnedFile($v['receipt_file_id'], 'user', $userId, 'receipt');
            $receiptHash = $file['original_sha256'];
        }
        $ref = strtoupper(preg_replace('/\s+/', '', $v['transfer_reference']) ?? '');
        return $this->db->transaction(function () use ($userId, $v, $ref, $receiptHash) {
            $this->db->one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            $pending = (int) $this->db->value("SELECT COUNT(*) FROM deposits WHERE user_id = ? AND status = 'pending'", [$userId]);
            if ($pending >= $this->settings->int('deposits.max_pending_per_user')) {
                throw ApiException::unprocessable('deposits.too_many_pending');
            }
            try {
                $id = $this->db->insert('deposits', [
                    'public_id' => Uuid::v4(),
                    'user_id' => $userId,
                    'amount' => $v['amount'],
                    'transfer_reference' => $ref,
                    'reference_flag' => 1,
                    'source_card_last4' => $v['source_card_last4'] ?? null,
                    'transferred_at' => $v['transferred_at'] ?? null,
                    'receipt_file_id' => $v['receipt_file_id'] ?? null,
                    'receipt_sha256' => $receiptHash,
                    'receipt_flag' => $receiptHash ? 1 : null,
                    'status' => 'pending',
                    'user_note' => $v['note'] ?? null,
                    'created_at' => Clock::db(),
                ]);
            } catch (\PDOException $e) {
                if (Database::isDuplicateKey($e)) {
                    throw ApiException::conflict('deposits.duplicate_receipt');
                }
                throw $e;
            }
            $this->audit->log('deposits.created', 'deposit', $id, null, ['amount' => $v['amount'], 'reference' => $ref]);
            return $this->present($this->db->one('SELECT * FROM deposits WHERE id = ?', [$id]), false);
        });
    }

    public function present(array $d, bool $staff): array
    {
        $out = [
            'id' => $d['public_id'],
            'amount' => (int) $d['amount'],
            'transfer_reference' => $d['transfer_reference'],
            'source_card_last4' => $d['source_card_last4'],
            'transferred_at' => Clock::iso($d['transferred_at']),
            'receipt_file_id' => $d['receipt_file_id'],
            'status' => $d['status'],
            'status_label' => Lang::label('deposit_status', $d['status']),
            'decision_reason' => $d['decision_reason'],
            'reviewed_at' => Clock::iso($d['reviewed_at']),
            'created_at' => Clock::iso($d['created_at']),
        ];
        if ($staff) {
            $u = $this->db->one('SELECT public_id, display_name, card_masked FROM users WHERE id = ?', [$d['user_id']]);
            $out['user'] = ['id' => $u['public_id'], 'display_name' => $u['display_name'], 'registered_card' => $u['card_masked']];
            $out['reviewed_by'] = $d['reviewed_by'] !== null ? (int) $d['reviewed_by'] : null;
            $out['user_note'] = $d['user_note'];
        }
        return $out;
    }

    public function mine(int $userId, int $page, int $perPage): array
    {
        return Paginator::paginate($this->db, 'SELECT * FROM deposits WHERE user_id = ?', 'SELECT COUNT(*) FROM deposits WHERE user_id = ?', [$userId], 'id DESC', $page, $perPage, fn ($d) => $this->present($d, false));
    }

    public function findForUser(int $userId, string $publicId): array
    {
        $d = $this->db->one('SELECT * FROM deposits WHERE public_id = ? AND user_id = ?', [$publicId, $userId]) ?? throw ApiException::notFound();
        return $this->present($d, false);
    }

    public function list(?string $status, int $page, int $perPage): array
    {
        $w = $status ? 'status = ?' : '1=1';
        $p = $status ? [$status] : [];
        return Paginator::paginate($this->db, "SELECT * FROM deposits WHERE $w", "SELECT COUNT(*) FROM deposits WHERE $w", $p, $status === 'pending' ? 'id ASC' : 'id DESC', $page, $perPage, fn ($d) => $this->present($d, true));
    }

    public function find(string $publicId): array
    {
        return $this->present($this->db->one('SELECT * FROM deposits WHERE public_id = ?', [$publicId]) ?? throw ApiException::notFound(), true);
    }

    public function approve(AuthContext $actor, string $publicId): array
    {
        [$d, $replay] = $this->db->transaction(function () use ($actor, $publicId) {
            $d = $this->db->one('SELECT * FROM deposits WHERE public_id = ? FOR UPDATE', [$publicId]) ?? throw ApiException::notFound();
            if ($d['status'] !== 'pending') {
                throw ApiException::conflict('deposits.already_reviewed');
            }
            $jid = $this->ledger->post('deposit', [
                ['account' => 'user_available', 'account_id' => (int) $d['user_id'], 'amount' => (int) $d['amount'], 'entry_type' => 'deposit'],
                ['account' => 'external', 'account_id' => 0, 'amount' => -(int) $d['amount'], 'entry_type' => 'deposit'],
            ], [
                'reference_type' => 'deposit',
                'reference_id' => (int) $d['id'],
                'idempotency_key' => 'deposit:' . $d['id'],
                'description_key' => 'wallet.desc.deposit',
                'actor_type' => $actor->type,
                'actor_id' => $actor->id,
            ]);
            $this->db->update('deposits', ['status' => 'approved', 'reviewed_by' => $actor->id, 'reviewed_at' => Clock::db(), 'journal_id' => $jid], 'id = ?', [$d['id']]);
            $this->audit->log('deposits.approved', 'deposit', $d['id'], ['status' => 'pending'], ['status' => 'approved', 'journal_id' => $jid, 'amount' => (int) $d['amount']], [], $actor->type, $actor->id);
            return [$this->db->one('SELECT * FROM deposits WHERE id = ?', [$d['id']]), false];
        });
        $this->notifications->notifyUser((int) $d['user_id'], 'deposit_approved', ['amount' => number_format((int) $d['amount'])], 'deposit', $d['public_id']);
        return $this->present($d, true);
    }

    public function reject(AuthContext $actor, string $publicId, string $reason): array
    {
        $d = $this->db->transaction(function () use ($actor, $publicId, $reason) {
            $d = $this->db->one('SELECT * FROM deposits WHERE public_id = ? FOR UPDATE', [$publicId]) ?? throw ApiException::notFound();
            if ($d['status'] !== 'pending') {
                throw ApiException::conflict('deposits.already_reviewed');
            }
            $this->db->update('deposits', [
                'status' => 'rejected', 'reviewed_by' => $actor->id, 'reviewed_at' => Clock::db(), 'decision_reason' => $reason,
                'reference_flag' => null, 'receipt_flag' => null,
            ], 'id = ?', [$d['id']]);
            $this->audit->log('deposits.rejected', 'deposit', $d['id'], ['status' => 'pending'], ['status' => 'rejected'], ['reason' => $reason]);
            return $this->db->one('SELECT * FROM deposits WHERE id = ?', [$d['id']]);
        });
        $this->notifications->notifyUser((int) $d['user_id'], 'deposit_rejected', ['amount' => number_format((int) $d['amount']), 'reason' => $reason], 'deposit', $d['public_id']);
        return $this->present($d, true);
    }

    /** Public-safe latest approved deposits for the home screen (masked name + amount only). */
    public function latestPublic(int $limit = 10): array
    {
        $rows = $this->db->all(
            "SELECT d.amount, d.reviewed_at, u.display_name FROM deposits d JOIN users u ON u.id = d.user_id
             WHERE d.status = 'approved' ORDER BY d.reviewed_at DESC LIMIT " . max(1, min(50, $limit))
        );
        return array_map(fn ($r) => [
            'display_name' => self::maskName($r['display_name']),
            'amount' => (int) $r['amount'],
            'approved_at' => Clock::iso($r['reviewed_at']),
        ], $rows);
    }

    public static function maskName(string $name): string
    {
        $len = mb_strlen($name);
        if ($len <= 2) {
            return mb_substr($name, 0, 1) . '*';
        }
        return mb_substr($name, 0, 2) . str_repeat('*', min(4, $len - 2));
    }
}
