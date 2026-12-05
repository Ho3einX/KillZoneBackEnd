<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Logger;
use App\Core\RequestContext;

/**
 * Append-only audit trail. The application never updates or deletes rows in
 * audit_logs; secrets in before/after metadata are redacted before storage.
 */
final class AuditService
{
    public function __construct(private readonly Database $db, private readonly RequestContext $ctx)
    {
    }

    public function log(string $action, ?string $targetType = null, int|string|null $targetId = null, ?array $before = null, ?array $after = null, array $meta = [], ?string $actorType = null, ?int $actorId = null): void
    {
        $this->db->insert('audit_logs', [
            'actor_type' => $actorType ?? $this->ctx->actorType(),
            'actor_id' => $actorId ?? $this->ctx->actorId(),
            'action' => substr($action, 0, 100),
            'target_type' => $targetType,
            'target_id' => $targetId === null ? null : (string) $targetId,
            'request_id' => $this->ctx->requestId ?: null,
            'ip' => $this->ctx->ip !== '0.0.0.0' ? $this->ctx->ip : null,
            'before_json' => $before === null ? null : json_encode(Logger::redact($before), JSON_UNESCAPED_UNICODE),
            'after_json' => $after === null ? null : json_encode(Logger::redact($after), JSON_UNESCAPED_UNICODE),
            'meta_json' => $meta ? json_encode(Logger::redact($meta), JSON_UNESCAPED_UNICODE) : null,
            'created_at' => Clock::db(),
        ]);
    }
}
