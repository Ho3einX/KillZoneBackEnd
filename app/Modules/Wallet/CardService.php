<?php

declare(strict_types=1);

namespace App\Modules\Wallet;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Modules\Notifications\NotificationService;
use App\Repositories\UserRepository;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Card;
use App\Support\Crypto;
use App\Support\Paginator;

/**
 * Private bank card details (encrypted at rest, masked everywhere).
 * First card: saved after explicit user confirmation. Changes: explicit
 * confirmation + staff review when wallet.card_change_requires_review is on.
 * There is no automatic bank verification of card ownership.
 */
final class CardService
{
    public function __construct(
        private readonly Database $db,
        private readonly UserRepository $users,
        private readonly Crypto $crypto,
        private readonly SettingsService $settings,
        private readonly AuditService $audit,
        private readonly NotificationService $notifications,
    ) {
    }

    public function current(int $userId): array
    {
        $u = $this->users->find($userId);
        $pending = $this->db->one("SELECT * FROM card_change_requests WHERE user_id = ? AND status = 'pending'", [$userId]);
        return [
            'card' => $u['card_masked'] ? ['masked' => $u['card_masked'], 'holder' => $u['card_holder'], 'confirmed_at' => Clock::iso($u['card_confirmed_at'])] : null,
            'pending_change' => $pending ? ['id' => (int) $pending['id'], 'masked' => $pending['card_masked'], 'holder' => $pending['card_holder'], 'created_at' => Clock::iso($pending['created_at'])] : null,
            'review_required_for_changes' => $this->settings->bool('wallet.card_change_requires_review'),
        ];
    }

    /** Full card number for internal payout processing only (never returned to clients). */
    public function decryptedCard(int $userId): ?string
    {
        return $this->crypto->decrypt($this->users->find($userId)['card_number_enc'] ?? null);
    }

    public function submit(int $userId, string $number, string $holder, bool $confirm): array
    {
        if (!$confirm) {
            throw new ApiException('wallet.card_confirm_required', 422, [], [], 'confirmation_required');
        }
        $u = $this->users->find($userId);
        $now = Clock::db();
        if ($u['card_masked'] === null || !$this->settings->bool('wallet.card_change_requires_review')) {
            $this->users->update($userId, [
                'card_number_enc' => $this->crypto->encrypt($number),
                'card_number_hash' => $this->crypto->hmac($number, 'card'),
                'card_masked' => Card::mask($number),
                'card_holder' => $holder,
                'card_confirmed_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->log('wallet.card_set', 'user', $userId, ['card' => $u['card_masked']], ['card' => Card::mask($number)]);
            return ['status' => 'saved', 'message_key' => 'wallet.card_saved'] + $this->current($userId);
        }
        try {
            $id = $this->db->insert('card_change_requests', [
                'user_id' => $userId,
                'card_number_enc' => $this->crypto->encrypt($number),
                'card_masked' => Card::mask($number),
                'card_holder' => $holder,
                'status' => 'pending',
                'pending_flag' => 1,
                'user_confirmed_at' => $now,
                'created_at' => $now,
            ]);
        } catch (\PDOException $e) {
            if (Database::isDuplicateKey($e)) {
                throw ApiException::conflict('wallet.card_change_exists');
            }
            throw $e;
        }
        $this->audit->log('wallet.card_change_requested', 'user', $userId, null, ['request_id' => $id, 'card' => Card::mask($number)]);
        return ['status' => 'pending_review', 'message_key' => 'wallet.card_pending_review'] + $this->current($userId);
    }

    public function listRequests(string $status, int $page, int $perPage): array
    {
        return Paginator::paginate(
            $this->db,
            'SELECT r.*, u.public_id upid, u.display_name, u.card_masked current_masked FROM card_change_requests r JOIN users u ON u.id = r.user_id WHERE r.status = ?',
            'SELECT COUNT(*) FROM card_change_requests r WHERE r.status = ?',
            [$status],
            'r.id ASC',
            $page,
            $perPage,
            fn ($r) => [
                'id' => (int) $r['id'],
                'user' => ['id' => $r['upid'], 'display_name' => $r['display_name']],
                'current_card' => $r['current_masked'],
                'new_card' => $r['card_masked'],
                'holder' => $r['card_holder'],
                'status' => $r['status'],
                'created_at' => Clock::iso($r['created_at']),
                'reviewed_at' => Clock::iso($r['reviewed_at']),
                'review_reason' => $r['review_reason'],
            ]
        );
    }

    public function decide(AuthContext $actor, int $requestId, bool $approve, ?string $reason): void
    {
        $uid = $this->db->transaction(function () use ($actor, $requestId, $approve, $reason) {
            $r = $this->db->one('SELECT * FROM card_change_requests WHERE id = ? FOR UPDATE', [$requestId]);
            if (!$r || $r['status'] !== 'pending') {
                throw ApiException::notFound();
            }
            if ($approve) {
                $number = $this->crypto->decrypt($r['card_number_enc']);
                $this->users->update((int) $r['user_id'], [
                    'card_number_enc' => $r['card_number_enc'],
                    'card_number_hash' => $number ? $this->crypto->hmac($number, 'card') : null,
                    'card_masked' => $r['card_masked'],
                    'card_holder' => $r['card_holder'],
                    'card_confirmed_at' => $r['user_confirmed_at'],
                    'updated_at' => Clock::db(),
                ]);
            }
            $this->db->update('card_change_requests', [
                'status' => $approve ? 'approved' : 'rejected', 'pending_flag' => null,
                'reviewed_by' => $actor->id, 'reviewed_at' => Clock::db(), 'review_reason' => $reason,
            ], 'id = ?', [$requestId]);
            $this->audit->log($approve ? 'wallet.card_change_approved' : 'wallet.card_change_rejected', 'user', $r['user_id'], null, ['request_id' => $requestId, 'card' => $r['card_masked']], ['reason' => $reason]);
            return (int) $r['user_id'];
        });
        $this->notifications->notifyUser($uid, 'card_change_decided', ['status' => __($approve ? 'notifications.approved_word' : 'notifications.rejected_word')], 'wallet', null);
    }
}
