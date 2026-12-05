<?php

declare(strict_types=1);

namespace App\Modules\Security;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Logger;
use App\Core\RequestContext;

/**
 * Records security events and authentication attempts. Never stores
 * passwords, OTP values, or tokens - only safe metadata.
 */
final class SecurityService
{
    public function __construct(
        private readonly Database $db,
        private readonly RequestContext $ctx,
        private readonly Logger $logger,
    ) {
    }

    public function event(string $type, string $severity = 'info', ?string $accountType = null, ?int $accountId = null, array $details = []): void
    {
        $this->db->insert('security_events', [
            'type' => $type,
            'severity' => $severity,
            'account_type' => $accountType,
            'account_id' => $accountId,
            'ip' => $this->ctx->ip,
            'user_agent' => $this->ctx->userAgent ?: null,
            'endpoint' => $this->ctx->endpoint ? substr($this->ctx->endpoint, 0, 191) : null,
            'request_id' => $this->ctx->requestId ?: null,
            'details_json' => $details ? json_encode(Logger::redact($details), JSON_UNESCAPED_UNICODE) : null,
            'created_at' => Clock::db(),
        ]);
        if ($severity !== 'info') {
            $this->logger->warning('security_event', ['type' => $type, 'account_type' => $accountType, 'account_id' => $accountId]);
        }
    }

    public function attempt(string $accountType, string $identifier, bool $success, ?string $reason = null): void
    {
        $this->db->insert('login_attempts', [
            'account_type' => $accountType,
            'identifier' => mb_substr(strtolower($identifier), 0, 254),
            'ip' => $this->ctx->ip,
            'device_id' => $this->ctx->deviceId,
            'user_agent' => $this->ctx->userAgent ?: null,
            'endpoint' => $this->ctx->endpoint ? substr($this->ctx->endpoint, 0, 191) : null,
            'success' => $success ? 1 : 0,
            'reason' => $reason,
            'created_at' => Clock::db(),
        ]);
    }
}
