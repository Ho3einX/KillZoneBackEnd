<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Clock;
use App\Services\Mail\ArrayMailer;
use Tests\Factory;
use Tests\TestCase;

final class AuthTest extends TestCase
{
    use Factory;

    private function otpFromMail(string $email): string
    {
        $m = ArrayMailer::last($email);
        $this->assertNotNull($m, 'no mail sent');
        preg_match('/(\d{6})/', $m['body'], $mm);
        return $mm[1];
    }

    public function testRejectsNonGmailWithPersianFieldError(): void
    {
        foreach (['a@googlemail.com', 'a@gmail.co', 'a@mail.gmail.com'] as $e) {
            $r = $this->call('POST', '/api/v1/auth/otp/request', ['email' => $e]);
            $this->assertStatus(422, $r);
            $this->assertArrayHasKey('email', $this->json($r)['errors']);
            $this->assertPersian($this->json($r)['errors']['email'][0]);
        }
        $this->assertCount(0, ArrayMailer::$sent);
    }

    public function testEnumerationProtectionIdenticalResponses(): void
    {
        $this->createUser(['email' => 'known@gmail.com']);
        $a = $this->json($this->call('POST', '/api/v1/auth/otp/request', ['email' => 'known@gmail.com']));
        $b = $this->json($this->call('POST', '/api/v1/auth/otp/request', ['email' => 'unknown@gmail.com']));
        unset($a['request_id'], $b['request_id']);
        $this->assertSame($a, $b);
        $this->assertCount(2, ArrayMailer::$sent);
    }

    public function testOtpStoredHashedAndFullRegistrationFlow(): void
    {
        $this->call('POST', '/api/v1/auth/otp/request', ['email' => 'New.Player@gmail.com']);
        $code = $this->otpFromMail('new.player@gmail.com');
        $row = $this->db->one('SELECT * FROM otp_codes WHERE email = ?', ['new.player@gmail.com']);
        $this->assertNotSame($code, $row['code_hash']);
        $this->assertStringNotContainsString($code, $row['code_hash']);

        $r = $this->call('POST', '/api/v1/auth/otp/verify', ['email' => 'new.player@gmail.com', 'code' => $code]);
        $this->assertStatus(200, $r);
        $d = $this->json($r)['data'];
        $this->assertSame('registration_required', $d['status']);

        $profile = ['registration_token' => $d['registration_token'], 'codm_uid' => '6789012345', 'codm_username' => 'Ghost', 'phone' => '۰۹۱۲۳۴۵۶۷۸۹', 'display_name' => 'گوست', 'device_name' => 'Pixel 8', 'os' => 'android', 'os_version' => '14', 'app_version' => '1.0.0'];
        $r = $this->call('POST', '/api/v1/auth/register', $profile);
        $this->assertStatus(201, $r);
        $data = $this->json($r)['data'];
        $this->assertNotEmpty($data['tokens']['access_token']);
        $this->assertSame('09123456789', $data['user']['phone']);
        $this->assertNotSame('6789012345', $data['user']['id'], 'internal id separate from CODM UID');

        // registration token cannot be reused
        $r2 = $this->call('POST', '/api/v1/auth/register', array_merge($profile, ['codm_uid' => '1111111']));
        $this->assertStatus(401, $r2);

        // the session works
        $me = $this->call('POST', '/api/v1/auth/logout', [], $data['tokens']['access_token']);
        $this->assertStatus(200, $me);
    }

    public function testExistingUserGetsSession(): void
    {
        $this->createUser(['email' => 'known@gmail.com']);
        $this->call('POST', '/api/v1/auth/otp/request', ['email' => 'known@gmail.com']);
        $r = $this->call('POST', '/api/v1/auth/otp/verify', ['email' => 'known@gmail.com', 'code' => $this->otpFromMail('known@gmail.com')]);
        $this->assertSame('authenticated', $this->json($r)['data']['status']);
        $this->assertNotEmpty($this->json($r)['data']['tokens']['refresh_token']);
    }

    public function testOtpExpiresAfterFiveMinutes(): void
    {
        Clock::freeze();
        $this->call('POST', '/api/v1/auth/otp/request', ['email' => 'exp@gmail.com']);
        $code = $this->otpFromMail('exp@gmail.com');
        Clock::advance('+301 seconds');
        $r = $this->call('POST', '/api/v1/auth/otp/verify', ['email' => 'exp@gmail.com', 'code' => $code]);
        $this->assertStatus(422, $r);
        $this->assertSame('otp_invalid', $this->json($r)['code']);
    }

    public function testOtpSingleUse(): void
    {
        $this->call('POST', '/api/v1/auth/otp/request', ['email' => 'once@gmail.com']);
        $code = $this->otpFromMail('once@gmail.com');
        $this->assertStatus(200, $this->call('POST', '/api/v1/auth/otp/verify', ['email' => 'once@gmail.com', 'code' => $code]));
        $this->assertStatus(422, $this->call('POST', '/api/v1/auth/otp/verify', ['email' => 'once@gmail.com', 'code' => $code]));
    }

    public function testOtpAttemptLimitInvalidatesCode(): void
    {
        $this->call('POST', '/api/v1/auth/otp/request', ['email' => 'brute@gmail.com']);
        $code = $this->otpFromMail('brute@gmail.com');
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 1; $i <= 5; $i++) {
            $r = $this->call('POST', '/api/v1/auth/otp/verify', ['email' => 'brute@gmail.com', 'code' => $wrong]);
            $this->assertStatus(422, $r);
        }
        $this->assertSame('otp_locked', $this->json($r)['code']);
        // even the correct code is now rejected
        $this->assertStatus(422, $this->call('POST', '/api/v1/auth/otp/verify', ['email' => 'brute@gmail.com', 'code' => $code]));
        $this->assertSame(5, (int) $this->db->value("SELECT COUNT(*) FROM login_attempts WHERE identifier='brute@gmail.com' AND reason='wrong_code'"));
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM login_attempts WHERE reason LIKE '%" . $code . "%'"));
    }

    public function testResendCooldownProgressiveAndHourlyLimit(): void
    {
        Clock::freeze();
        $e = 'spam@gmail.com';
        $this->assertStatus(200, $this->call('POST', '/api/v1/auth/otp/request', ['email' => $e]));
        $r = $this->call('POST', '/api/v1/auth/otp/request', ['email' => $e]);
        $this->assertStatus(429, $r);
        $this->assertSame('otp_cooldown', $this->json($r)['code']);
        $this->assertPersian($this->json($r)['message']);
        Clock::advance('+61 seconds');
        $this->assertStatus(200, $this->call('POST', '/api/v1/auth/otp/request', ['email' => $e]));
        // second resend needs 120s (progressive)
        Clock::advance('+61 seconds');
        $this->assertStatus(429, $this->call('POST', '/api/v1/auth/otp/request', ['email' => $e]));
        Clock::advance('+60 seconds');
        $this->assertStatus(200, $this->call('POST', '/api/v1/auth/otp/request', ['email' => $e]));
        // previous codes were invalidated: only newest valid
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM otp_codes WHERE email = ? AND invalidated_at IS NULL', [$e]));
        // hourly cap
        $this->setting('otp', ['per_email_per_hour' => 3]);
        Clock::advance('+900 seconds');
        $r = $this->call('POST', '/api/v1/auth/otp/request', ['email' => $e]);
        $this->assertStatus(429, $r);
        $this->assertSame('otp_email_limit', $this->json($r)['code']);
    }

    public function testPerIpOtpLimit(): void
    {
        $this->setting('otp', ['per_ip_per_hour' => 2]);
        $this->assertStatus(200, $this->call('POST', '/api/v1/auth/otp/request', ['email' => 'a1@gmail.com']));
        $this->assertStatus(200, $this->call('POST', '/api/v1/auth/otp/request', ['email' => 'a2@gmail.com']));
        $r = $this->call('POST', '/api/v1/auth/otp/request', ['email' => 'a3@gmail.com']);
        $this->assertStatus(429, $r);
        $this->assertSame('otp_ip_limit', $this->json($r)['code']);
    }

    public function testAccessTokenExpiry(): void
    {
        $u = $this->createUser();
        Clock::freeze();
        $s = $this->sessionFor('user', (int) $u['id']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/auth/logout', [], $s['access_token']) );
        $s2 = $this->sessionFor('user', (int) $u['id']);
        Clock::advance('+901 seconds');
        $r = $this->call('POST', '/api/v1/auth/logout', [], $s2['access_token']);
        $this->assertStatus(401, $r);
        $this->assertSame('token_expired', $this->json($r)['code']);
    }

    public function testRefreshRotationAndReuseDetection(): void
    {
        $u = $this->createUser();
        $s = $this->sessionFor('user', (int) $u['id']);
        $r1 = $this->call('POST', '/api/v1/auth/refresh', ['refresh_token' => $s['refresh_token']]);
        $this->assertStatus(200, $r1);
        $new = $this->json($r1)['data']['tokens'];
        $this->assertNotSame($s['refresh_token'], $new['refresh_token']);
        $this->assertSame($s['session_id'], $new['session_id']);

        // reuse the OLD token -> session revoked + security event
        $r2 = $this->call('POST', '/api/v1/auth/refresh', ['refresh_token' => $s['refresh_token']]);
        $this->assertStatus(401, $r2);
        $this->assertSame('refresh_token_reused', $this->json($r2)['code']);
        $this->assertNotNull($this->db->value('SELECT revoked_at FROM sessions WHERE id = ?', [$s['session_id']]));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM security_events WHERE type = 'refresh_token_reuse'"));
        // the newest token from the rotated chain is now dead too
        $this->assertStatus(401, $this->call('POST', '/api/v1/auth/refresh', ['refresh_token' => $new['refresh_token']]));
        // and the access token is rejected immediately
        $this->assertStatus(401, $this->call('POST', '/api/v1/auth/logout', [], $new['access_token']));
    }

    public function testLogoutRevokesImmediately(): void
    {
        $u = $this->createUser();
        $s = $this->sessionFor('user', (int) $u['id']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/auth/logout', [], $s['access_token']));
        $r = $this->call('POST', '/api/v1/auth/logout', [], $s['access_token']);
        $this->assertStatus(401, $r);
        $this->assertSame('session_revoked', $this->json($r)['code']);
        $this->assertStatus(401, $this->call('POST', '/api/v1/auth/refresh', ['refresh_token' => $s['refresh_token']]));
    }

    public function testTokenPurposeBinding(): void
    {
        $tokens = $this->app->get(\App\Modules\Sessions\TokenService::class);
        $reg = $tokens->issueRegistrationToken('x@gmail.com')['registration_token'];
        $r = $this->call('POST', '/api/v1/auth/logout', [], $reg);
        $this->assertStatus(401, $r);
        // a user token cannot be used on admin routes
        $u = $this->createUser();
        $this->assertStatus(403, $this->call('POST', '/api/v1/admin/auth/change-password', ['current_password' => 'x', 'new_password' => 'y'], $this->userToken($u)));
    }

    public function testBannedUserCannotLogin(): void
    {
        $this->createUser(['email' => 'bad@gmail.com', 'status' => 'banned']);
        $this->call('POST', '/api/v1/auth/otp/request', ['email' => 'bad@gmail.com']);
        $r = $this->call('POST', '/api/v1/auth/otp/verify', ['email' => 'bad@gmail.com', 'code' => $this->otpFromMail('bad@gmail.com')]);
        $this->assertStatus(403, $r);
    }

    public function testAdminLoginLockoutAndForcedPasswordChange(): void
    {
        [$admin] = $this->createAdmin([], ['must_change_password' => 1, 'password' => 'TempPass123456', 'username' => 'adm_lock']);
        for ($i = 0; $i < 5; $i++) {
            $r = $this->call('POST', '/api/v1/admin/auth/login', ['username' => 'adm_lock', 'password' => 'wrong-password']);
            $this->assertStatus(401, $r);
            $this->assertPersian($this->json($r)['message']);
        }
        $r = $this->call('POST', '/api/v1/admin/auth/login', ['username' => 'adm_lock', 'password' => 'TempPass123456']);
        $this->assertStatus(429, $r);
        $this->assertSame('admin_locked', $this->json($r)['code']);
        // a different IP is not locked by this username+IP lockout
        $r = $this->call('POST', '/api/v1/admin/auth/login', ['username' => 'adm_lock', 'password' => 'TempPass123456'], null, [], ['REMOTE_ADDR' => '198.51.100.99']);
        $this->assertStatus(200, $r);
        $d = $this->json($r)['data'];
        $this->assertTrue($d['account']['must_change_password']);
        $tok = $d['tokens']['access_token'];
        // forced change: other admin routes blocked
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM login_attempts WHERE reason LIKE '%TempPass%'"));
        $bad = $this->call('POST', '/api/v1/admin/auth/change-password', ['current_password' => 'TempPass123456', 'new_password' => 'short'], $tok);
        $this->assertStatus(422, $bad);
        $ok = $this->call('POST', '/api/v1/admin/auth/change-password', ['current_password' => 'TempPass123456', 'new_password' => 'BrandNewPass2026'], $tok);
        $this->assertStatus(200, $ok);
        $this->assertSame(0, (int) $this->db->value('SELECT must_change_password FROM admins WHERE id = ?', [$admin['id']]));
    }

    public function testNoAdminPasswordRecovery(): void
    {
        $r = $this->call('POST', '/api/v1/admin/auth/forgot-password', ['username' => 'x']);
        $this->assertStatus(404, $r);
        $this->assertPersian($this->json($r)['message']);
    }
}
