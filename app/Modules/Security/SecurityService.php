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
        private readonly \App\Services\SettingsService $settings,
        private readonly \App\Modules\Notifications\NotificationService $notifications,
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
        if ($severity === 'critical') {
            $this->surfaceToOwner($type);
        }
    }

    /** Surface critical events to the Owner (in-app), at most once per type per 10 minutes. */
    private function surfaceToOwner(string $type): void
    {
        $ownerId = $this->db->value('SELECT id FROM admins WHERE is_owner = 1 LIMIT 1');
        if (!$ownerId) {
            return;
        }
        $recent = $this->db->value(
            "SELECT 1 FROM notifications WHERE recipient_type = 'admin' AND recipient_id = ? AND type = 'security_alert' AND data_json = ? AND created_at > ?",
            [$ownerId, json_encode(['event' => $type]), Clock::dbOffset('-10 minutes')]
        );
        if (!$recent) {
            $this->notifications->create('admin', (int) $ownerId, 'security_alert', ['detail' => \App\Core\Lang::get('security.critical_event', ['type' => $type])], null, null, ['event' => $type]);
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
        if (!$success) {
            $this->evaluateAutoBlock($this->ctx->ip);
        }
    }

    /**
     * Risk-aware temporary auto-block: requires BOTH a high failure count and
     * failures across several distinct identifiers within the window, so a
     * shared NAT with a few failed logins is not blocked. Blocks are always
     * temporary and escalate (doubling) on repeat offences, capped.
     */
    public function evaluateAutoBlock(string $ip): bool
    {
        if (!$this->settings->bool('ip_protection.auto_block_enabled') || $ip === '0.0.0.0') {
            return false;
        }
        $window = $this->settings->int('ip_protection.window_seconds');
        $since = Clock::dbOffset("-{$window} seconds");
        $row = $this->db->one(
            'SELECT COUNT(*) c, COUNT(DISTINCT identifier) d FROM login_attempts WHERE ip = ? AND success = 0 AND created_at > ?',
            [$ip, $since]
        );
        if ((int) $row['c'] < $this->settings->int('ip_protection.failure_threshold')
            || (int) $row['d'] < $this->settings->int('ip_protection.distinct_identifier_threshold')) {
            return false;
        }
        $active = $this->db->value(
            'SELECT 1 FROM ip_blocks WHERE ip = ? AND unblocked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)',
            [$ip, Clock::db()]
        );
        if ($active) {
            return false;
        }
        $prior = (int) $this->db->value("SELECT COUNT(*) FROM ip_blocks WHERE ip = ? AND source = 'auto' AND created_at > ?", [$ip, Clock::dbOffset('-24 hours')]);
        $minutes = min(
            $this->settings->int('ip_protection.block_minutes') * (2 ** min(6, $prior)),
            $this->settings->int('ip_protection.max_block_minutes')
        );
        $this->db->insert('ip_blocks', [
            'ip' => $ip,
            'reason' => 'auto: ' . (int) $row['c'] . ' failed auth attempts across ' . (int) $row['d'] . ' identifiers',
            'source' => 'auto',
            'expires_at' => Clock::dbOffset("+{$minutes} minutes"),
            'created_at' => Clock::db(),
        ]);
        $this->event('ip_auto_blocked', 'critical', null, null, ['ip' => $ip, 'minutes' => $minutes, 'failures' => (int) $row['c']]);
        return true;
    }
}
