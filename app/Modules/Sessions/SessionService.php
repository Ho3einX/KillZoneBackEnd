<?php

declare(strict_types=1);

namespace App\Modules\Sessions;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Services\AuditService;
use App\Services\SettingsService;

/**
 * Device session management.
 * - Current-device logout is always allowed.
 * - Terminating OTHER sessions (one, or all) requires the current session to be
 *   at least N full days old (default 5). The Owner is exempt.
 * - The Owner can terminate any User/Admin session immediately.
 */
final class SessionService
{
    public function __construct(
        private readonly Database $db,
        private readonly TokenService $tokens,
        private readonly SettingsService $settings,
        private readonly AuditService $audit,
    ) {
    }

    public function minAgeDays(): int
    {
        return max(0, $this->settings->int('sessions.min_age_days_to_revoke_others'));
    }

    /** Timestamp when the current session may terminate other sessions. */
    public function eligibleAt(AuthContext $auth): int
    {
        return Clock::ts($auth->sessionCreatedAt) + $this->minAgeDays() * 86400;
    }

    private function assertMayRevokeOthers(AuthContext $auth): void
    {
        if ($auth->isOwner()) {
            return;
        }
        if (Clock::now()->getTimestamp() < $this->eligibleAt($auth)) {
            throw new ApiException('sessions.too_young', 403, ['days' => $this->minAgeDays()], [], 'session_too_young');
        }
    }

    public function list(AuthContext $auth): array
    {
        $rows = $this->db->all(
            'SELECT * FROM sessions WHERE account_type = ? AND account_id = ? AND revoked_at IS NULL AND expires_at > ? ORDER BY last_active_at DESC',
            [$auth->accountType(), $auth->id, Clock::db()]
        );
        $eligible = $auth->isOwner() || Clock::now()->getTimestamp() >= $this->eligibleAt($auth);
        return [
            'items' => array_map(fn ($s) => self::present($s, $auth->sessionId), $rows),
            'can_revoke_others' => $eligible,
            'can_revoke_others_at' => $auth->isOwner() ? null : gmdate('Y-m-d\TH:i:s\Z', $this->eligibleAt($auth)),
        ];
    }

    public static function present(array $s, ?string $currentSid = null): array
    {
        return [
            'id' => $s['id'],
            'current' => $currentSid !== null && $s['id'] === $currentSid,
            'device_name' => $s['device_name'],
            'os' => $s['os'],
            'os_version' => $s['os_version'],
            'app_version' => $s['app_version'],
            'ip' => $s['ip'],
            'last_ip' => $s['last_ip'],
            'login_at' => Clock::iso($s['created_at']),
            'last_active_at' => Clock::iso($s['last_active_at']),
            'revoked_at' => Clock::iso($s['revoked_at'] ?? null),
        ];
    }

    public function revoke(AuthContext $auth, string $sid): void
    {
        if ($sid === $auth->sessionId) {
            throw ApiException::unprocessable('sessions.use_logout');
        }
        $s = $this->db->one('SELECT * FROM sessions WHERE id = ? AND account_type = ? AND account_id = ? AND revoked_at IS NULL', [$sid, $auth->accountType(), $auth->id]);
        if (!$s) {
            throw ApiException::notFound(); // IDOR-safe: other accounts' sessions look nonexistent
        }
        $this->assertMayRevokeOthers($auth);
        $this->tokens->revokeSessionRow($sid, 'revoked_by_self', $auth->type, $auth->id);
        $this->audit->log('session.revoked', 'session', $sid);
    }

    public function revokeOthers(AuthContext $auth): int
    {
        $this->assertMayRevokeOthers($auth);
        $n = $this->tokens->revokeAll($auth->accountType(), $auth->id, 'revoked_others', $auth->type, $auth->id, $auth->sessionId);
        $this->audit->log('session.revoked_others', $auth->accountType(), $auth->id, null, null, ['count' => $n]);
        return $n;
    }

    /** Logout everywhere (including current). Terminates other sessions, so the N-day rule applies. */
    public function logoutAll(AuthContext $auth): int
    {
        $this->assertMayRevokeOthers($auth);
        $n = $this->tokens->revokeAll($auth->accountType(), $auth->id, 'logout_all', $auth->type, $auth->id);
        $this->audit->log('session.logout_all', $auth->accountType(), $auth->id, null, null, ['count' => $n]);
        return $n;
    }

    public function setPushToken(AuthContext $auth, ?string $token): void
    {
        $this->db->update('sessions', ['push_token' => $token], 'id = ?', [$auth->sessionId]);
    }

    // ---- Owner operations -------------------------------------------------

    public function ownerList(string $accountType, int $accountId, bool $includeRevoked): array
    {
        $sql = 'SELECT * FROM sessions WHERE account_type = ? AND account_id = ?' . ($includeRevoked ? '' : ' AND revoked_at IS NULL') . ' ORDER BY created_at DESC LIMIT 200';
        return array_map(fn ($s) => self::present($s), $this->db->all($sql, [$accountType, $accountId]));
    }

    public function ownerRevoke(AuthContext $owner, string $sid): void
    {
        $s = $this->db->one('SELECT * FROM sessions WHERE id = ?', [$sid]);
        if (!$s) {
            throw ApiException::notFound();
        }
        $this->tokens->revokeSessionRow($sid, 'revoked_by_owner', 'owner', $owner->id);
        $this->audit->log('owner.session_revoked', 'session', $sid, null, null, ['account_type' => $s['account_type'], 'account_id' => (int) $s['account_id']]);
    }

    public function ownerRevokeAccount(AuthContext $owner, string $accountType, int $accountId): int
    {
        $n = $this->tokens->revokeAll($accountType, $accountId, 'revoked_by_owner', 'owner', $owner->id, $accountType === 'admin' && $accountId === $owner->id ? $owner->sessionId : null);
        $this->audit->log('owner.account_sessions_revoked', $accountType, $accountId, null, null, ['count' => $n]);
        return $n;
    }
}
