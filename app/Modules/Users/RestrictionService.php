<?php

declare(strict_types=1);

namespace App\Modules\Users;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Database;
use App\Core\Lang;
use App\Services\AuditService;

/**
 * Granular capability restrictions (join rooms, create teams, withdrawals, ...).
 * Enforced by every related service through assertAllowed().
 */
final class RestrictionService
{
    public function __construct(private readonly Database $db, private readonly AuditService $audit)
    {
    }

    public function activeFor(int $userId, ?string $type = null): array
    {
        $sql = "SELECT * FROM user_restrictions WHERE user_id = ? AND status = 'active' AND starts_at <= ? AND (ends_at IS NULL OR ends_at > ?)";
        $p = [$userId, Clock::db(), Clock::db()];
        if ($type !== null) {
            $sql .= ' AND type = ?';
            $p[] = $type;
        }
        return $this->db->all($sql . ' ORDER BY id DESC', $p);
    }

    public function isRestricted(int $userId, string $type): bool
    {
        return (bool) $this->activeFor($userId, $type);
    }

    public function assertAllowed(int $userId, string $type): void
    {
        if ($this->isRestricted($userId, $type)) {
            throw new ApiException('errors.restricted', 403, ['capability' => Lang::label('restriction_type', $type)], [], 'restricted');
        }
    }

    public function add(int $userId, string $type, string $reason, ?string $endsAt, int $adminId, ?string $startsAt = null): array
    {
        if (!$this->db->value('SELECT 1 FROM restriction_types WHERE code = ? AND active = 1', [$type])) {
            throw new \App\Core\ValidationException(['type' => [__('users.restriction_type_invalid')]]);
        }
        if ($endsAt !== null && $endsAt <= Clock::db()) {
            throw \App\Core\ValidationException::field('ends_at', 'validation.after', ['other' => __('common.now')]);
        }
        return $this->db->transaction(function () use ($userId, $type, $reason, $endsAt, $adminId, $startsAt) {
            $this->db->one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($this->isRestricted($userId, $type)) {
                throw ApiException::conflict('users.restriction_exists');
            }
            $id = $this->db->insert('user_restrictions', [
                'user_id' => $userId,
                'type' => $type,
                'reason' => $reason,
                'issued_by' => $adminId,
                'starts_at' => $startsAt ?? Clock::db(),
                'ends_at' => $endsAt,
                'status' => 'active',
                'created_at' => Clock::db(),
            ]);
            $this->audit->log('users.restriction_added', 'user', $userId, null, ['type' => $type, 'ends_at' => $endsAt, 'reason' => $reason]);
            return $this->present($this->db->one('SELECT * FROM user_restrictions WHERE id = ?', [$id]), true);
        });
    }

    public function lift(int $restrictionId, int $adminId, ?string $reason): array
    {
        $row = $this->db->one('SELECT * FROM user_restrictions WHERE id = ?', [$restrictionId]);
        if (!$row) {
            throw ApiException::notFound();
        }
        $this->db->run(
            "UPDATE user_restrictions SET status = 'lifted', lifted_by = ?, lifted_at = ?, lift_reason = ? WHERE id = ? AND status = 'active'",
            [$adminId, Clock::db(), $reason, $restrictionId]
        );
        $this->audit->log('users.restriction_lifted', 'user', $row['user_id'], ['type' => $row['type']], null, ['restriction_id' => $restrictionId, 'reason' => $reason]);
        return $this->present($this->db->one('SELECT * FROM user_restrictions WHERE id = ?', [$restrictionId]), true);
    }

    /** Full history for staff, or active-only for the user. */
    public function history(int $userId, bool $staff): array
    {
        $rows = $staff
            ? $this->db->all('SELECT * FROM user_restrictions WHERE user_id = ? ORDER BY id DESC', [$userId])
            : $this->activeFor($userId);
        return array_map(fn ($r) => $this->present($r, $staff), $rows);
    }

    public function present(array $r, bool $staff): array
    {
        $effective = $r['status'];
        if ($effective === 'active' && $r['ends_at'] !== null && Clock::ts($r['ends_at']) <= Clock::now()->getTimestamp()) {
            $effective = 'expired';
        }
        $out = [
            'id' => (int) $r['id'],
            'type' => $r['type'],
            'type_label' => Lang::label('restriction_type', $r['type']),
            'reason' => $r['reason'],
            'status' => $effective,
            'status_label' => Lang::label('restriction_status', $effective),
            'starts_at' => Clock::iso($r['starts_at']),
            'ends_at' => Clock::iso($r['ends_at']),
        ];
        if ($staff) {
            $out += [
                'issued_by' => (int) $r['issued_by'],
                'lifted_by' => $r['lifted_by'] !== null ? (int) $r['lifted_by'] : null,
                'lifted_at' => Clock::iso($r['lifted_at']),
                'lift_reason' => $r['lift_reason'],
                'created_at' => Clock::iso($r['created_at']),
            ];
        }
        return $out;
    }

    /** Cron: mark time-limited restrictions as expired. */
    public function expireDue(): int
    {
        return $this->db->run("UPDATE user_restrictions SET status = 'expired' WHERE status = 'active' AND ends_at IS NOT NULL AND ends_at <= ?", [Clock::db()])->rowCount();
    }
}
