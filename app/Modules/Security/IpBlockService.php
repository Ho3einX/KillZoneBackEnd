<?php

declare(strict_types=1);

namespace App\Modules\Security;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Database;
use App\Services\AuditService;
use App\Support\Paginator;

/**
 * IP blocklist. Automatic blocks are always temporary (risk-aware, see
 * SecurityService::evaluateAutoBlock); only the Owner can create permanent blocks.
 */
final class IpBlockService
{
    public function __construct(
        private readonly Database $db,
        private readonly AuditService $audit,
        private readonly SecurityService $security,
    ) {
    }

    public function activeBlock(string $ip): ?array
    {
        return $this->db->one(
            'SELECT * FROM ip_blocks WHERE ip = ? AND unblocked_at IS NULL AND (expires_at IS NULL OR expires_at > ?) ORDER BY id DESC LIMIT 1',
            [$ip, Clock::db()]
        );
    }

    public function assertNotBlocked(string $ip): void
    {
        if ($this->activeBlock($ip)) {
            throw new ApiException('errors.ip_blocked', 403, [], [], 'ip_blocked');
        }
    }

    public function block(string $ip, string $reason, ?string $expiresAt, int $actorId, string $actorIp): array
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new \App\Core\ValidationException(['ip' => [__('security.ip_invalid')]]);
        }
        if ($ip === $actorIp) {
            throw ApiException::unprocessable('security.cannot_block_self');
        }
        $id = $this->db->insert('ip_blocks', [
            'ip' => $ip,
            'reason' => $reason,
            'source' => 'manual',
            'created_by' => $actorId,
            'expires_at' => $expiresAt,
            'created_at' => Clock::db(),
        ]);
        $this->audit->log('security.ip_blocked', 'ip_block', $id, null, ['ip' => $ip, 'reason' => $reason, 'expires_at' => $expiresAt]);
        $this->security->event('ip_blocked_manual', 'warning', 'admin', $actorId, ['ip' => $ip]);
        return $this->present($this->db->one('SELECT * FROM ip_blocks WHERE id = ?', [$id]));
    }

    public function unblock(int $id, int $actorId, ?string $reason): void
    {
        $row = $this->db->one('SELECT * FROM ip_blocks WHERE id = ?', [$id]);
        if (!$row) {
            throw ApiException::notFound();
        }
        $this->db->run('UPDATE ip_blocks SET unblocked_at = ?, unblocked_by = ?, unblock_reason = ? WHERE id = ? AND unblocked_at IS NULL', [Clock::db(), $actorId, $reason, $id]);
        $this->audit->log('security.ip_unblocked', 'ip_block', $id, ['ip' => $row['ip']], null, ['reason' => $reason]);
    }

    public function list(int $page, int $perPage, bool $activeOnly, ?string $ip): array
    {
        $where = ['1=1'];
        $p = [];
        if ($activeOnly) {
            $where[] = 'unblocked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)';
            $p[] = Clock::db();
        }
        if ($ip) {
            $where[] = 'ip = ?';
            $p[] = $ip;
        }
        $w = implode(' AND ', $where);
        return Paginator::paginate($this->db, "SELECT * FROM ip_blocks WHERE $w", "SELECT COUNT(*) FROM ip_blocks WHERE $w", $p, 'id DESC', $page, $perPage, fn ($r) => $this->present($r));
    }

    public function present(array $r): array
    {
        $active = $r['unblocked_at'] === null && ($r['expires_at'] === null || Clock::ts($r['expires_at']) > Clock::now()->getTimestamp());
        return [
            'id' => (int) $r['id'],
            'ip' => $r['ip'],
            'reason' => $r['reason'],
            'source' => $r['source'],
            'active' => $active,
            'permanent' => $r['expires_at'] === null,
            'expires_at' => Clock::iso($r['expires_at']),
            'created_at' => Clock::iso($r['created_at']),
            'unblocked_at' => Clock::iso($r['unblocked_at']),
        ];
    }
}
