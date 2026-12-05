<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Database;
use App\Core\RequestContext;
use App\Modules\Security\SecurityService;
use App\Modules\Sessions\TokenService;
use App\Repositories\AdminRepository;
use App\Services\AuditService;
use App\Services\SettingsService;

/**
 * Admin/Owner username+password login with progressive lockout keyed on
 * username+IP, username+device and a higher username-wide threshold.
 * There is intentionally NO password recovery flow for admins.
 */
final class AdminAuthService
{
    private static ?string $dummyHash = null;

    public function __construct(
        private readonly Database $db,
        private readonly AdminRepository $admins,
        private readonly TokenService $tokens,
        private readonly SecurityService $security,
        private readonly SettingsService $settings,
        private readonly RequestContext $ctx,
        private readonly AuditService $audit,
        private readonly Config $config,
    ) {
    }

    public static function hashPassword(string $plain): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($plain, PASSWORD_ARGON2ID);
        }
        return password_hash($plain, PASSWORD_DEFAULT);
    }

    /** Seconds remaining in a lockout for this login context, 0 if none. */
    public function lockoutRemaining(string $username): int
    {
        $window = $this->settings->int('admin_security.failure_window_seconds');
        $max = max(1, $this->settings->int('admin_security.max_failures'));
        $since = Clock::dbOffset("-{$window} seconds");
        $checks = [
            ['identifier = ? AND ip = ?', [$username, $this->ctx->ip], $max],
            ['identifier = ?', [$username], $max * 4],
        ];
        if ($this->ctx->deviceId) {
            $checks[] = ['identifier = ? AND device_id = ?', [$username, $this->ctx->deviceId], $max];
        }
        $remaining = 0;
        foreach ($checks as [$where, $params, $limit]) {
            $lastSuccess = $this->db->value(
                "SELECT MAX(created_at) FROM login_attempts WHERE account_type = 'admin' AND success = 1 AND $where",
                $params
            );
            $from = ($lastSuccess && $lastSuccess > $since) ? $lastSuccess : $since;
            $row = $this->db->one(
                "SELECT COUNT(*) c, MAX(created_at) last FROM login_attempts WHERE account_type = 'admin' AND success = 0 AND created_at > ? AND $where",
                array_merge([$from], $params)
            );
            $fails = (int) $row['c'];
            if ($fails >= $limit) {
                $base = $this->settings->int('admin_security.lockout_base_seconds');
                $dur = min($base * (2 ** min(10, $fails - $limit)), $this->settings->int('admin_security.lockout_max_seconds'));
                $left = Clock::ts($row['last']) + $dur - Clock::now()->getTimestamp();
                $remaining = max($remaining, $left);
            }
        }
        return max(0, $remaining);
    }

    public function login(string $username, string $password, array $device): array
    {
        $username = strtolower(trim($username));
        $left = $this->lockoutRemaining($username);
        if ($left > 0) {
            $this->security->attempt('admin', $username, false, 'locked_out');
            throw new ApiException('auth.admin_locked', 429, ['seconds' => $left], [], 'admin_locked', ['Retry-After' => (string) $left]);
        }
        $admin = $this->admins->findByUsername($username);
        // Unknown usernames still pay the hashing cost (timing equalization).
        $ok = password_verify($password, $admin['password_hash'] ?? (self::$dummyHash ??= self::hashPassword(bin2hex(random_bytes(8)))));
        if (!$admin || !$ok || $admin['status'] !== 'active') {
            $reason = !$admin ? 'unknown_user' : (!$ok ? 'bad_password' : 'disabled');
            $this->security->attempt('admin', $username, false, $reason);
            $this->progressiveDelay($username);
            if ($admin && $ok && $admin['status'] !== 'active') {
                $this->security->event('disabled_admin_login', 'warning', 'admin', (int) $admin['id']);
            }
            throw new ApiException('auth.admin_login_failed', 401, [], [], 'invalid_credentials');
        }
        if (password_needs_rehash($admin['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
            $this->db->update('admins', ['password_hash' => self::hashPassword($password)], 'id = ?', [$admin['id']]);
        }
        $this->security->attempt('admin', $username, true, null);
        $this->db->update('admins', ['last_login_at' => Clock::db()], 'id = ?', [$admin['id']]);
        $pair = $this->tokens->createSession('admin', (int) $admin['id'], $device);
        $type = (int) $admin['is_owner'] === 1 ? 'owner' : 'admin';
        $this->audit->log('auth.admin_login', 'admin', $admin['id'], null, null, ['session_id' => $pair['session_id']], $type, (int) $admin['id']);
        return [
            'tokens' => $pair,
            'account' => [
                'id' => $admin['public_id'],
                'username' => $admin['username'],
                'type' => $type,
                'must_change_password' => (bool) $admin['must_change_password'],
                'permissions' => $this->admins->permissions($admin),
            ],
        ];
    }

    private function progressiveDelay(string $username): void
    {
        if ($this->config->get('app.env') === 'testing') {
            return;
        }
        $fails = (int) $this->db->value(
            "SELECT COUNT(*) FROM login_attempts WHERE account_type='admin' AND identifier = ? AND success = 0 AND created_at > ?",
            [$username, Clock::dbOffset('-15 minutes')]
        );
        usleep(min(1_000_000, 150_000 * $fails));
    }

    public function changePassword(AuthContext $auth, string $current, string $new): void
    {
        $admin = $this->admins->find($auth->id);
        if (!(bool) $admin['must_change_password'] && !$this->settings->bool('admin_security.allow_self_password_change') && !$auth->isOwner()) {
            throw ApiException::forbidden('auth.password_change_disabled');
        }
        if (!password_verify($current, $admin['password_hash'])) {
            $this->security->attempt('admin', $admin['username'], false, 'change_password_bad_current');
            throw new \App\Core\ValidationException(['current_password' => [__('errors.password_confirmation_failed')]]);
        }
        if (hash_equals($current, $new)) {
            throw new \App\Core\ValidationException(['new_password' => [__('auth.password_same')]]);
        }
        $this->db->update('admins', [
            'password_hash' => self::hashPassword($new),
            'must_change_password' => 0,
            'password_changed_at' => Clock::db(),
            'updated_at' => Clock::db(),
        ], 'id = ?', [$auth->id]);
        $this->tokens->revokeAll('admin', $auth->id, 'password_changed', $auth->type, $auth->id, $auth->sessionId);
        $this->audit->log('auth.admin_password_changed', 'admin', $auth->id);
    }
}
