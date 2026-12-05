<?php

declare(strict_types=1);

namespace App\Modules\Rewards;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Modules\Notifications\NotificationService;
use App\Services\AuditService;
use App\Support\Uuid;

/**
 * Admin-created badges/awards, granted and revoked manually with full history.
 * No badge is granted automatically (e.g. no automatic "Headshot" from kills).
 */
final class BadgeService
{
    public function __construct(
        private readonly Database $db,
        private readonly AuditService $audit,
        private readonly NotificationService $notifications,
    ) {
    }

    public static function present(array $b): array
    {
        return [
            'id' => $b['public_id'],
            'name' => $b['name'],
            'description' => $b['description'],
            'category' => $b['category'],
            'image_file_id' => $b['image_file_id'],
            'expires_at' => Clock::iso($b['expires_at']),
            'active' => (bool) $b['active'],
        ];
    }

    public function catalog(bool $includeInactive): array
    {
        return array_map([self::class, 'present'], $this->db->all('SELECT * FROM badges' . ($includeInactive ? '' : ' WHERE active = 1') . ' ORDER BY id DESC'));
    }

    public function find(string $publicId): array
    {
        return $this->db->one('SELECT * FROM badges WHERE public_id = ?', [$publicId]) ?? throw ApiException::notFound();
    }

    public function create(AuthContext $a, array $v): array
    {
        $now = Clock::db();
        $id = $this->db->insert('badges', [
            'public_id' => Uuid::v4(), 'name' => $v['name'], 'description' => $v['description'] ?? null, 'category' => $v['category'] ?? null,
            'image_file_id' => $v['image_file_id'] ?? null, 'expires_at' => $v['expires_at'] ?? null, 'active' => 1,
            'created_by' => $a->id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit->log('badges.created', 'badge', $id, null, $v);
        return self::present($this->db->one('SELECT * FROM badges WHERE id = ?', [$id]));
    }

    public function update(string $publicId, array $v): array
    {
        $b = $this->find($publicId);
        $v['updated_at'] = Clock::db();
        if (isset($v['active'])) {
            $v['active'] = $v['active'] ? 1 : 0;
        }
        $this->db->update('badges', $v, 'id = ?', [$b['id']]);
        $this->audit->log('badges.updated', 'badge', $b['id'], array_intersect_key($b, $v), $v);
        return self::present($this->find($publicId));
    }

    public function grant(AuthContext $a, int $userId, string $badgePublicId, ?string $reason, ?string $expiresAt): array
    {
        $b = $this->find($badgePublicId);
        if (!(int) $b['active']) {
            throw ApiException::unprocessable('badges.not_granted');
        }
        try {
            $id = $this->db->insert('user_badges', [
                'user_id' => $userId, 'badge_id' => $b['id'], 'status' => 'active', 'active_flag' => 1, 'granted_by' => $a->id,
                'reason' => $reason, 'granted_at' => Clock::db(), 'expires_at' => $expiresAt ?? $b['expires_at'],
            ]);
        } catch (\PDOException $e) {
            if (Database::isDuplicateKey($e)) {
                throw ApiException::conflict('badges.already_granted');
            }
            throw $e;
        }
        $this->audit->log('badges.granted', 'user', $userId, null, ['badge_id' => (int) $b['id'], 'user_badge_id' => $id], ['reason' => $reason]);
        $this->notifications->notifyUser($userId, 'badge_granted', ['badge' => $b['name']], 'profile', null);
        return ['user_badge_id' => $id, 'badge' => self::present($b)];
    }

    public function revoke(AuthContext $a, int $userBadgeId, string $reason): void
    {
        $ub = $this->db->one('SELECT * FROM user_badges WHERE id = ?', [$userBadgeId]) ?? throw ApiException::notFound();
        $n = $this->db->run(
            "UPDATE user_badges SET status = 'revoked', active_flag = NULL, revoked_by = ?, revoked_at = ?, revoke_reason = ? WHERE id = ? AND status = 'active'",
            [$a->id, Clock::db(), $reason, $userBadgeId]
        )->rowCount();
        if ($n !== 1) {
            throw ApiException::conflict('badges.not_granted');
        }
        $this->audit->log('badges.revoked', 'user', $ub['user_id'], null, ['user_badge_id' => $userBadgeId], ['reason' => $reason]);
    }

    /** Active (non-revoked, non-expired) badges for public display. */
    public function activeFor(int $userId): array
    {
        $rows = $this->db->all(
            "SELECT ub.granted_at, ub.expires_at, b.* FROM user_badges ub JOIN badges b ON b.id = ub.badge_id
             WHERE ub.user_id = ? AND ub.status = 'active' AND (ub.expires_at IS NULL OR ub.expires_at > ?) ORDER BY ub.id DESC",
            [$userId, Clock::db()]
        );
        return array_map(fn ($r) => self::present($r) + ['granted_at' => Clock::iso($r['granted_at'])], $rows);
    }

    /** Full grant/revoke history (staff). */
    public function history(int $userId): array
    {
        $rows = $this->db->all('SELECT ub.*, b.public_id bpid, b.name FROM user_badges ub JOIN badges b ON b.id = ub.badge_id WHERE ub.user_id = ? ORDER BY ub.id DESC', [$userId]);
        return array_map(fn ($r) => [
            'user_badge_id' => (int) $r['id'], 'badge' => ['id' => $r['bpid'], 'name' => $r['name']], 'status' => $r['status'],
            'granted_by' => (int) $r['granted_by'], 'reason' => $r['reason'], 'granted_at' => Clock::iso($r['granted_at']), 'expires_at' => Clock::iso($r['expires_at']),
            'revoked_by' => $r['revoked_by'] !== null ? (int) $r['revoked_by'] : null, 'revoked_at' => Clock::iso($r['revoked_at']), 'revoke_reason' => $r['revoke_reason'],
        ], $rows);
    }
}
