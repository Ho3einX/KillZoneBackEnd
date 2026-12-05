<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Modules\Security\SecurityService;
use App\Services\AuditService;
use App\Services\Http\HttpClient;
use App\Services\SettingsService;
use App\Support\Jwt;

/**
 * Optional Firebase Cloud Messaging (HTTP v1) delivery from a retryable outbox,
 * driven by cron (no background worker). In-app notifications are always
 * persisted first and are never lost if push fails. Credentials stay outside
 * the web root and are never logged or returned to clients.
 */
final class PushService
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly HttpClient $http,
        private readonly Logger $logger,
        private readonly AuditService $audit,
        private readonly SecurityService $security,
        private readonly Config $config,
    ) {
    }

    /** @return array{0:?array,1:?string} [credentials, error reason] */
    private function credentials(): array
    {
        $path = (string) ($this->settings->get('firebase.credentials_path') ?? '');
        $project = (string) ($this->settings->get('firebase.project_id') ?? '');
        if ($path === '' || $project === '') {
            return [null, 'not_configured'];
        }
        $publicDir = realpath(KZ_ROOT . '/public');
        $real = realpath($path);
        if ($real === false || !is_readable($real)) {
            return [null, 'unreadable'];
        }
        if ($publicDir && str_starts_with($real, $publicDir)) {
            return [null, 'inside_public_root'];
        }
        $json = json_decode((string) file_get_contents($real), true);
        if (!is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
            return [null, 'invalid_json'];
        }
        return [['project_id' => $project, 'client_email' => $json['client_email'], 'private_key' => $json['private_key']], null];
    }

    public function enabled(): bool
    {
        return $this->settings->moduleEnabled('push');
    }

    private function accessToken(array $cred): ?string
    {
        $cache = $this->config->get('paths.private', KZ_ROOT . '/storage/private') . '/fcm_token.json';
        if (is_file($cache)) {
            $c = json_decode((string) file_get_contents($cache), true);
            if (is_array($c) && ($c['exp'] ?? 0) > time() + 60 && ($c['sub'] ?? '') === hash('sha256', $cred['client_email'])) {
                return $c['token'];
            }
        }
        $now = time();
        $header = Jwt::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = Jwt::b64(json_encode(['iss' => $cred['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
        $key = openssl_pkey_get_private($cred['private_key']);
        if ($key === false || !openssl_sign("$header.$claims", $sig, $key, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        $assertion = "$header.$claims." . Jwt::b64($sig);
        $resp = $this->http->request('POST', 'https://oauth2.googleapis.com/token', ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion]));
        $data = json_decode($resp['body'], true);
        if ($resp['status'] !== 200 || empty($data['access_token'])) {
            return null;
        }
        @file_put_contents($cache, json_encode(['token' => $data['access_token'], 'exp' => $now + (int) ($data['expires_in'] ?? 3600), 'sub' => hash('sha256', $cred['client_email'])]), LOCK_EX);
        @chmod($cache, 0600);
        return $data['access_token'];
    }

    /** Owner check of the Firebase configuration. Invalid config => Persian admin error + safe audit/security event. */
    public function testConfiguration(): array
    {
        [$cred, $err] = $this->credentials();
        $token = $cred ? $this->accessToken($cred) : null;
        if (!$cred || !$token) {
            $reason = $err ?? 'token_request_failed';
            $this->audit->log('push.config_invalid', 'settings', 'firebase', null, null, ['reason' => $reason]);
            $this->security->event('firebase_config_invalid', 'warning', null, null, ['reason' => $reason]);
            throw new ApiException('notifications.push_config_invalid', 422, [], [], 'push_config_invalid', [], ['reason' => $reason]);
        }
        return ['ok' => true, 'project_id' => $cred['project_id']];
    }

    /** Cron task: deliver due outbox items with exponential backoff. */
    public function processOutbox(int $batch = 100): array
    {
        $stats = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'retry' => 0];
        $due = $this->db->all("SELECT * FROM push_outbox WHERE status = 'pending' AND next_attempt_at <= ? ORDER BY id LIMIT " . (int) $batch, [Clock::db()]);
        if (!$due) {
            return $stats;
        }
        if (!$this->enabled()) {
            foreach ($due as $o) {
                $this->db->update('push_outbox', ['status' => 'skipped', 'last_error' => 'push_disabled'], 'id = ?', [$o['id']]);
                $stats['skipped']++;
            }
            return $stats;
        }
        [$cred, $err] = $this->credentials();
        $token = $cred ? $this->accessToken($cred) : null;
        foreach ($due as $o) {
            $n = $this->db->one('SELECT * FROM notifications WHERE id = ?', [$o['notification_id']]);
            $tokens = $n ? $this->db->column(
                "SELECT DISTINCT push_token FROM sessions WHERE account_type = 'user' AND account_id = ? AND revoked_at IS NULL AND push_token IS NOT NULL AND expires_at > ?",
                [$n['recipient_id'], Clock::db()]
            ) : [];
            if (!$tokens) {
                $this->db->update('push_outbox', ['status' => 'skipped', 'last_error' => 'no_device_token'], 'id = ?', [$o['id']]);
                $stats['skipped']++;
                continue;
            }
            $ok = false;
            $error = $err ?? 'token_request_failed';
            if ($token) {
                foreach ($tokens as $t) {
                    $payload = ['message' => [
                        'token' => $t,
                        'notification' => ['title' => $n['title'], 'body' => $n['body']],
                        'data' => array_filter(['type' => $n['type'], 'deep_link_type' => $n['deep_link_type'], 'deep_link_id' => $n['deep_link_id'], 'notification_id' => (string) $n['id']], fn ($x) => $x !== null),
                    ]];
                    $resp = $this->http->request('POST', 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($cred['project_id']) . '/messages:send',
                        ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'], json_encode($payload, JSON_UNESCAPED_UNICODE));
                    if ($resp['status'] === 200) {
                        $ok = true;
                    } else {
                        $error = 'fcm_http_' . $resp['status'];
                    }
                }
            }
            $attempts = (int) $o['attempts'] + 1;
            if ($ok) {
                $this->db->update('push_outbox', ['status' => 'sent', 'attempts' => $attempts, 'sent_at' => Clock::db(), 'last_error' => null], 'id = ?', [$o['id']]);
                $stats['sent']++;
            } elseif ($attempts >= self::MAX_ATTEMPTS) {
                $this->db->update('push_outbox', ['status' => 'failed', 'attempts' => $attempts, 'last_error' => $error], 'id = ?', [$o['id']]);
                $stats['failed']++;
            } else {
                $this->db->update('push_outbox', ['attempts' => $attempts, 'last_error' => $error, 'next_attempt_at' => Clock::dbOffset('+' . (60 * (2 ** $attempts)) . ' seconds')], 'id = ?', [$o['id']]);
                $stats['retry']++;
            }
        }
        if ($stats['failed'] || $stats['retry']) {
            $this->logger->warning('push_delivery_issues', $stats);
        }
        return $stats;
    }
}
