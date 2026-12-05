<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Database;
use App\Services\AuditService;
use App\Support\Paginator;

/** Read-only, filterable views over the append-only audit trail and security records. */
final class AuditQueryService
{
    public function __construct(private readonly Database $db, private readonly AuditService $audit)
    {
    }

    private static function range(array $f, string $col, array &$where, array &$p): void
    {
        if (!empty($f['from'])) {
            $where[] = "$col >= ?";
            $p[] = $f['from'];
        }
        if (!empty($f['to'])) {
            $where[] = "$col < ?";
            $p[] = $f['to'];
        }
    }

    public function logs(array $f, int $page, int $perPage): array
    {
        $where = ['1=1'];
        $p = [];
        foreach (['actor_type', 'target_type', 'target_id', 'request_id', 'ip'] as $k) {
            if (!empty($f[$k])) {
                $where[] = "$k = ?";
                $p[] = $f[$k];
            }
        }
        if (!empty($f['actor_id'])) {
            $where[] = 'actor_id = ?';
            $p[] = (int) $f['actor_id'];
        }
        if (!empty($f['action'])) {
            $where[] = 'action LIKE ?';
            $p[] = addcslashes($f['action'], '%_\\') . '%';
        }
        self::range($f, 'created_at', $where, $p);
        $w = implode(' AND ', $where);
        return Paginator::paginate($this->db, "SELECT * FROM audit_logs WHERE $w", "SELECT COUNT(*) FROM audit_logs WHERE $w", $p, 'id DESC', $page, $perPage, fn ($r) => [
            'id' => (int) $r['id'],
            'actor_type' => $r['actor_type'],
            'actor_id' => $r['actor_id'] !== null ? (int) $r['actor_id'] : null,
            'action' => $r['action'],
            'target_type' => $r['target_type'],
            'target_id' => $r['target_id'],
            'request_id' => $r['request_id'],
            'ip' => $r['ip'],
            'before' => $r['before_json'] ? json_decode($r['before_json'], true) : null,
            'after' => $r['after_json'] ? json_decode($r['after_json'], true) : null,
            'meta' => $r['meta_json'] ? json_decode($r['meta_json'], true) : null,
            'created_at' => Clock::iso($r['created_at']),
        ]);
    }

    public function securityEvents(array $f, int $page, int $perPage): array
    {
        $where = ['1=1'];
        $p = [];
        foreach (['type', 'severity', 'ip', 'account_type'] as $k) {
            if (!empty($f[$k])) {
                $where[] = "$k = ?";
                $p[] = $f[$k];
            }
        }
        if (isset($f['acknowledged']) && $f['acknowledged'] !== null) {
            $where[] = $f['acknowledged'] ? 'acknowledged_at IS NOT NULL' : 'acknowledged_at IS NULL';
        }
        self::range($f, 'created_at', $where, $p);
        $w = implode(' AND ', $where);
        return Paginator::paginate($this->db, "SELECT * FROM security_events WHERE $w", "SELECT COUNT(*) FROM security_events WHERE $w", $p, 'id DESC', $page, $perPage, fn ($r) => [
            'id' => (int) $r['id'],
            'type' => $r['type'],
            'severity' => $r['severity'],
            'account_type' => $r['account_type'],
            'account_id' => $r['account_id'] !== null ? (int) $r['account_id'] : null,
            'ip' => $r['ip'],
            'user_agent' => $r['user_agent'],
            'endpoint' => $r['endpoint'],
            'request_id' => $r['request_id'],
            'details' => $r['details_json'] ? json_decode($r['details_json'], true) : null,
            'acknowledged_at' => Clock::iso($r['acknowledged_at']),
            'created_at' => Clock::iso($r['created_at']),
        ]);
    }

    public function acknowledge(int $id): void
    {
        $n = $this->db->run('UPDATE security_events SET acknowledged_at = ? WHERE id = ? AND acknowledged_at IS NULL', [Clock::db(), $id])->rowCount();
        if ($n !== 1 && !$this->db->value('SELECT 1 FROM security_events WHERE id = ?', [$id])) {
            throw ApiException::notFound();
        }
        $this->audit->log('security.event_acknowledged', 'security_event', $id);
    }

    public function loginAttempts(array $f, int $page, int $perPage): array
    {
        $where = ['1=1'];
        $p = [];
        foreach (['account_type', 'ip', 'reason'] as $k) {
            if (!empty($f[$k])) {
                $where[] = "$k = ?";
                $p[] = $f[$k];
            }
        }
        if (!empty($f['identifier'])) {
            $where[] = 'identifier = ?';
            $p[] = strtolower($f['identifier']);
        }
        if (isset($f['success']) && $f['success'] !== null) {
            $where[] = 'success = ?';
            $p[] = $f['success'] ? 1 : 0;
        }
        self::range($f, 'created_at', $where, $p);
        $w = implode(' AND ', $where);
        return Paginator::paginate($this->db, "SELECT * FROM login_attempts WHERE $w", "SELECT COUNT(*) FROM login_attempts WHERE $w", $p, 'id DESC', $page, $perPage, fn ($r) => [
            'id' => (int) $r['id'],
            'account_type' => $r['account_type'],
            'identifier' => $r['identifier'],
            'ip' => $r['ip'],
            'device_id' => $r['device_id'],
            'user_agent' => $r['user_agent'],
            'endpoint' => $r['endpoint'],
            'success' => (bool) $r['success'],
            'reason' => $r['reason'],
            'created_at' => Clock::iso($r['created_at']),
        ]);
    }
}
