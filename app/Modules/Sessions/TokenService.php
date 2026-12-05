<?php

declare(strict_types=1);

namespace App\Modules\Sessions;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Database;
use App\Core\RequestContext;
use App\Modules\Security\SecurityService;
use App\Repositories\AdminRepository;
use App\Repositories\UserRepository;
use App\Services\SettingsService;
use App\Support\Jwt;
use App\Support\Random;
use App\Support\Uuid;

/**
 * Device sessions, short-lived access tokens (HS256 JWT bound to account id,
 * account type, session id and purpose) and rotating opaque refresh tokens
 * (only SHA-256 hashes stored). Refresh-token reuse revokes the session.
 */
final class TokenService
{
    private string $secret;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly RequestContext $ctx,
        private readonly SecurityService $security,
        private readonly UserRepository $users,
        private readonly AdminRepository $admins,
        Config $config,
    ) {
        $key = (string) $config->get('app.key', '');
        $this->secret = hash_hmac('sha256', 'kz-jwt-v1', $key);
    }

    public function secret(): string
    {
        return $this->secret;
    }

    /** Create a new device session and its first token pair. */
    public function createSession(string $accountType, int $accountId, array $device = []): array
    {
        $sid = Uuid::v4();
        $days = $this->settings->int('auth.refresh_ttl_days') ?: 30;
        $now = Clock::db();
        $this->db->insert('sessions', [
            'id' => $sid,
            'account_type' => $accountType,
            'account_id' => $accountId,
            'device_name' => isset($device['device_name']) ? mb_substr((string) $device['device_name'], 0, 100) : null,
            'device_id' => $this->ctx->deviceId,
            'os' => isset($device['os']) ? mb_substr((string) $device['os'], 0, 30) : null,
            'os_version' => isset($device['os_version']) ? mb_substr((string) $device['os_version'], 0, 30) : null,
            'app_version' => isset($device['app_version']) ? mb_substr((string) $device['app_version'], 0, 30) : null,
            'ip' => $this->ctx->ip,
            'last_ip' => $this->ctx->ip,
            'user_agent' => $this->ctx->userAgent ?: null,
            'created_at' => $now,
            'last_active_at' => $now,
            'expires_at' => Clock::dbOffset("+{$days} days"),
        ]);
        $refresh = $this->issueRefresh($sid);
        $account = $accountType === 'user' ? $this->users->find($accountId) : $this->admins->find($accountId);
        $type = $accountType === 'user' ? 'user' : (((int) ($account['is_owner'] ?? 0) === 1) ? 'owner' : 'admin');
        return $this->pair($type, $accountId, $sid, $refresh);
    }

    private function issueRefresh(string $sid): string
    {
        $token = $sid . '.' . Random::token(32);
        $days = $this->settings->int('auth.refresh_ttl_days') ?: 30;
        $this->db->insert('refresh_tokens', [
            'session_id' => $sid,
            'token_hash' => hash('sha256', $token),
            'status' => 'active',
            'expires_at' => Clock::dbOffset("+{$days} days"),
            'created_at' => Clock::db(),
        ]);
        return $token;
    }

    private function pair(string $type, int $accountId, string $sid, string $refresh): array
    {
        $ttl = $this->settings->int('auth.access_ttl_seconds') ?: 900;
        $now = Clock::now()->getTimestamp();
        $access = Jwt::encode([
            'iss' => 'killzone',
            'sub' => $accountId,
            'typ' => $type,
            'sid' => $sid,
            'pur' => 'access',
            'iat' => $now,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(8)),
        ], $this->secret);
        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
            'access_expires_at' => gmdate('Y-m-d\TH:i:s\Z', $now + $ttl),
            'refresh_token' => $refresh,
            'session_id' => $sid,
        ];
    }

    /** Rotate a refresh token. Reuse of a rotated/revoked token revokes the whole session. */
    public function refresh(string $refreshToken): array
    {
        $hash = hash('sha256', $refreshToken);
        $result = $this->db->transaction(function () use ($hash) {
            $row = $this->db->one('SELECT * FROM refresh_tokens WHERE token_hash = ? FOR UPDATE', [$hash]);
            if (!$row) {
                return ['error' => 'invalid'];
            }
            $session = $this->db->one('SELECT * FROM sessions WHERE id = ? FOR UPDATE', [$row['session_id']]);
            if (!$session) {
                return ['error' => 'invalid'];
            }
            if ($row['status'] !== 'active') {
                if ($session['revoked_at'] === null) {
                    $this->revokeSessionRow($session['id'], 'refresh_reuse', 'system', null);
                }
                return ['error' => 'reuse', 'session' => $session];
            }
            if ($session['revoked_at'] !== null || Clock::ts($row['expires_at']) <= Clock::now()->getTimestamp()
                || Clock::ts($session['expires_at']) <= Clock::now()->getTimestamp()) {
                return ['error' => 'invalid'];
            }
            $account = $this->loadAccount($session['account_type'], (int) $session['account_id']);
            if ($account === null || !$this->accountActive($session['account_type'], $account)) {
                return ['error' => 'invalid'];
            }
            $this->db->update('refresh_tokens', ['status' => 'rotated', 'rotated_at' => Clock::db()], 'id = ?', [$row['id']]);
            $new = $this->issueRefresh($session['id']);
            $this->db->update('sessions', ['last_active_at' => Clock::db(), 'last_ip' => $this->ctx->ip], 'id = ?', [$session['id']]);
            $type = $session['account_type'] === 'user' ? 'user' : (((int) $account['is_owner'] === 1) ? 'owner' : 'admin');
            return ['pair' => $this->pair($type, (int) $session['account_id'], $session['id'], $new)];
        });

        if (($result['error'] ?? null) === 'reuse') {
            $s = $result['session'];
            $this->security->event('refresh_token_reuse', 'critical', $s['account_type'], (int) $s['account_id'], ['session_id' => $s['id']]);
            throw new ApiException('auth.refresh_reused', 401, [], [], 'refresh_token_reused');
        }
        if (isset($result['error'])) {
            $this->security->attempt('refresh', 'refresh_token', false, 'invalid_refresh');
            throw new ApiException('auth.refresh_invalid', 401, [], [], 'refresh_invalid');
        }
        return $result['pair'];
    }

    /** Validate an access token and build the auth context. Revocation is checked on every request. */
    public function authenticate(string $token): AuthContext
    {
        $claims = Jwt::decode($token, $this->secret);
        if ($claims === null || ($claims['pur'] ?? '') !== 'access' || empty($claims['sid']) || empty($claims['sub']) || empty($claims['typ'])) {
            throw new ApiException('errors.token_invalid', 401, [], [], 'token_invalid');
        }
        if ((int) ($claims['exp'] ?? 0) <= Clock::now()->getTimestamp()) {
            throw new ApiException('errors.token_expired', 401, [], [], 'token_expired');
        }
        $session = $this->db->one('SELECT * FROM sessions WHERE id = ?', [$claims['sid']]);
        $accountType = $claims['typ'] === 'user' ? 'user' : 'admin';
        if (!$session || $session['account_type'] !== $accountType || (int) $session['account_id'] !== (int) $claims['sub']) {
            throw new ApiException('errors.token_invalid', 401, [], [], 'token_invalid');
        }
        if ($session['revoked_at'] !== null) {
            throw new ApiException('errors.session_revoked', 401, [], [], 'session_revoked');
        }
        $account = $this->loadAccount($accountType, (int) $claims['sub']);
        if ($account === null) {
            throw new ApiException('errors.token_invalid', 401, [], [], 'token_invalid');
        }
        $type = $accountType === 'user' ? 'user' : ((int) $account['is_owner'] === 1 ? 'owner' : 'admin');
        if ($type !== $claims['typ']) {
            throw new ApiException('errors.token_invalid', 401, [], [], 'token_invalid');
        }
        $this->assertAccountUsable($accountType, $account);
        // Throttle last-active writes to once per minute.
        if (Clock::now()->getTimestamp() - Clock::ts($session['last_active_at']) >= 60 || $session['last_ip'] !== $this->ctx->ip) {
            $this->db->update('sessions', ['last_active_at' => Clock::db(), 'last_ip' => $this->ctx->ip], 'id = ?', [$session['id']]);
        }
        $perms = $accountType === 'admin' ? $this->admins->permissions($account) : [];
        return new AuthContext($type, (int) $account['id'], $session['id'], $account, $perms, $session['created_at']);
    }

    private function loadAccount(string $accountType, int $id): ?array
    {
        return $accountType === 'user' ? $this->users->find($id) : $this->admins->find($id);
    }

    private function accountActive(string $accountType, array $account): bool
    {
        try {
            $this->assertAccountUsable($accountType, $account);
            return true;
        } catch (ApiException) {
            return false;
        }
    }

    public function assertAccountUsable(string $accountType, array $account): void
    {
        if ($accountType === 'admin') {
            if ($account['status'] !== 'active') {
                throw new ApiException('errors.account_inactive', 403, [], [], 'account_inactive');
            }
            return;
        }
        switch ($account['status']) {
            case 'banned':
                throw new ApiException('errors.account_banned', 403, [], [], 'account_banned');
            case 'temporarily_suspended':
                if ($account['status_until'] === null || Clock::ts($account['status_until']) > Clock::now()->getTimestamp()) {
                    throw new ApiException('errors.account_suspended', 403, [], [], 'account_suspended');
                }
                break;
        }
    }

    public function revokeSessionRow(string $sid, string $reason, string $byType, ?int $byId): bool
    {
        $n = $this->db->run(
            'UPDATE sessions SET revoked_at = ?, revoke_reason = ?, revoked_by_type = ?, revoked_by_id = ? WHERE id = ? AND revoked_at IS NULL',
            [Clock::db(), $reason, $byType, $byId, $sid]
        )->rowCount();
        $this->db->run("UPDATE refresh_tokens SET status = 'revoked' WHERE session_id = ? AND status = 'active'", [$sid]);
        return $n === 1;
    }

    /** Revoke every session of an account (optionally except one). Returns count. */
    public function revokeAll(string $accountType, int $accountId, string $reason, string $byType, ?int $byId, ?string $exceptSid = null): int
    {
        $sids = $this->db->column(
            'SELECT id FROM sessions WHERE account_type = ? AND account_id = ? AND revoked_at IS NULL AND id <> ?',
            [$accountType, $accountId, $exceptSid ?? '']
        );
        $n = 0;
        foreach ($sids as $sid) {
            $n += $this->revokeSessionRow($sid, $reason, $byType, $byId) ? 1 : 0;
        }
        return $n;
    }

    /** Short-lived single-purpose registration token (can only complete profile creation). */
    public function issueRegistrationToken(string $email): array
    {
        $ttl = $this->settings->int('auth.registration_token_ttl_seconds') ?: 900;
        $jti = bin2hex(random_bytes(16));
        $now = Clock::now()->getTimestamp();
        $this->db->insert('registration_tokens', [
            'jti' => $jti,
            'email' => $email,
            'expires_at' => Clock::dbOffset("+{$ttl} seconds"),
            'created_at' => Clock::db(),
        ]);
        $token = Jwt::encode(['iss' => 'killzone', 'sub' => $email, 'pur' => 'registration', 'jti' => $jti, 'iat' => $now, 'exp' => $now + $ttl], $this->secret);
        return ['registration_token' => $token, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $now + $ttl)];
    }

    /** Verify registration token signature/purpose/expiry; returns [email, jti] or throws. */
    public function verifyRegistrationToken(string $token): array
    {
        $c = Jwt::decode($token, $this->secret);
        if ($c === null || ($c['pur'] ?? '') !== 'registration' || (int) ($c['exp'] ?? 0) <= Clock::now()->getTimestamp() || empty($c['jti'])) {
            throw new ApiException('auth.registration_token_invalid', 401, [], [], 'registration_token_invalid');
        }
        return [(string) $c['sub'], (string) $c['jti']];
    }
}
