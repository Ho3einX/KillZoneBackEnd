<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Core\RequestContext;
use App\Modules\Security\SecurityService;
use App\Services\Mail\MailerInterface;
use App\Services\SettingsService;
use App\Support\Random;

/**
 * Email OTP: 6-digit CSPRNG codes, stored only as keyed hashes, 5-minute TTL,
 * single use, max 5 wrong attempts, per-email / per-IP / global send limits,
 * resend cooldown with progressive (exponential) delay.
 */
final class OtpService
{
    private string $pepper;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly MailerInterface $mailer,
        private readonly RequestContext $ctx,
        private readonly SecurityService $security,
        private readonly Logger $logger,
        Config $config,
    ) {
        $this->pepper = hash_hmac('sha256', 'kz-otp-v1', (string) $config->get('app.key', ''));
    }

    private function hash(string $email, string $code): string
    {
        return hash_hmac('sha256', $email . '|' . $code, $this->pepper);
    }

    /** Sends an OTP. Response is identical whether or not the email is registered. */
    public function send(string $email): void
    {
        $now = Clock::now();
        $hourAgo = Clock::dbOffset('-1 hour');

        $global = (int) $this->db->value('SELECT COUNT(*) FROM otp_codes WHERE created_at > ?', [$hourAgo]);
        if ($global >= $this->settings->int('otp.global_per_hour')) {
            $this->security->event('otp_global_limit', 'warning');
            throw new ApiException('errors.too_many_requests', 429, ['seconds' => 600], [], 'otp_global_limit', ['Retry-After' => '600']);
        }
        $perIp = (int) $this->db->value('SELECT COUNT(*) FROM otp_codes WHERE ip = ? AND created_at > ?', [$this->ctx->ip, $hourAgo]);
        if ($perIp >= $this->settings->int('otp.per_ip_per_hour')) {
            $this->security->attempt('otp', $email, false, 'ip_send_limit');
            throw new ApiException('errors.too_many_requests', 429, ['seconds' => 3600], [], 'otp_ip_limit', ['Retry-After' => '3600']);
        }
        $recent = $this->db->all('SELECT created_at FROM otp_codes WHERE email = ? AND created_at > ? ORDER BY id DESC', [$email, $hourAgo]);
        $n = count($recent);
        if ($n >= $this->settings->int('otp.per_email_per_hour')) {
            $oldest = Clock::ts($recent[$n - 1]['created_at']);
            $wait = max(1, $oldest + 3600 - $now->getTimestamp());
            throw new ApiException('auth.otp_cooldown', 429, ['seconds' => $wait], [], 'otp_email_limit', ['Retry-After' => (string) $wait]);
        }
        if ($n > 0) {
            $base = $this->settings->int('otp.cooldown_seconds');
            $mult = max(1, $this->settings->int('otp.cooldown_multiplier'));
            $cooldown = min($base * ($mult ** ($n - 1)), $this->settings->int('otp.max_cooldown_seconds'));
            $elapsed = $now->getTimestamp() - Clock::ts($recent[0]['created_at']);
            if ($elapsed < $cooldown) {
                $wait = $cooldown - $elapsed;
                throw new ApiException('auth.otp_cooldown', 429, ['seconds' => $wait], [], 'otp_cooldown', ['Retry-After' => (string) $wait]);
            }
        }

        $code = Random::digits(6);
        $ttl = $this->settings->int('otp.ttl_seconds') ?: 300;
        $this->db->transaction(function () use ($email, $code, $ttl) {
            // Only the newest code is valid.
            $this->db->run('UPDATE otp_codes SET invalidated_at = ? WHERE email = ? AND consumed_at IS NULL AND invalidated_at IS NULL', [Clock::db(), $email]);
            $this->db->insert('otp_codes', [
                'email' => $email,
                'code_hash' => $this->hash($email, $code),
                'attempts' => 0,
                'max_attempts' => $this->settings->int('otp.max_attempts') ?: 5,
                'expires_at' => Clock::dbOffset("+{$ttl} seconds"),
                'ip' => $this->ctx->ip,
                'created_at' => Clock::db(),
            ]);
        });
        try {
            $this->mailer->send($email, __('auth.otp_mail_subject'), __('auth.otp_mail_body', ['code' => $code, 'minutes' => (int) ceil($ttl / 60)]));
        } catch (\Throwable $e) {
            $this->logger->error('otp_mail_failed', ['error' => get_class($e)]);
            throw new ApiException('errors.mail_failed', 503, [], [], 'mail_failed');
        }
    }

    /** Verifies and consumes an OTP atomically. Returns true on success; throws on failure. */
    public function verify(string $email, string $code): void
    {
        $row = $this->db->one(
            'SELECT * FROM otp_codes WHERE email = ? AND consumed_at IS NULL AND invalidated_at IS NULL ORDER BY id DESC LIMIT 1',
            [$email]
        );
        $nowTs = Clock::now()->getTimestamp();
        if (!$row || Clock::ts($row['expires_at']) <= $nowTs) {
            $this->security->attempt('otp', $email, false, $row ? 'expired' : 'no_active_code');
            throw new ApiException('auth.otp_invalid', 422, [], [], 'otp_invalid');
        }
        if (!hash_equals($row['code_hash'], $this->hash($email, $code))) {
            $this->db->run(
                // MySQL evaluates SET left-to-right: attempts is already incremented in the IF().
                'UPDATE otp_codes SET attempts = attempts + 1, invalidated_at = IF(attempts >= max_attempts, ?, invalidated_at) WHERE id = ?',
                [Clock::db(), $row['id']]
            );
            $this->security->attempt('otp', $email, false, 'wrong_code');
            if ((int) $row['attempts'] + 1 >= (int) $row['max_attempts']) {
                $this->security->event('otp_attempts_exhausted', 'warning', null, null, ['email_domain' => 'gmail.com']);
                throw new ApiException('auth.otp_locked', 422, [], [], 'otp_locked');
            }
            throw new ApiException('auth.otp_invalid', 422, [], [], 'otp_invalid');
        }
        // Atomic single-use consumption (guards against concurrent double verification).
        $n = $this->db->run(
            'UPDATE otp_codes SET consumed_at = ? WHERE id = ? AND consumed_at IS NULL AND invalidated_at IS NULL AND attempts < max_attempts AND expires_at > ?',
            [Clock::db(), $row['id'], Clock::db()]
        )->rowCount();
        if ($n !== 1) {
            $this->security->attempt('otp', $email, false, 'already_consumed');
            throw new ApiException('auth.otp_invalid', 422, [], [], 'otp_invalid');
        }
        $this->security->attempt('otp', $email, true, null);
    }
}
