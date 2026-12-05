<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Factory;
use Tests\TestCase;

final class OwnerSettingsTest extends TestCase
{
    use Factory;

    public function testSensitiveSettingsRequireOwnerAndPasswordConfirmation(): void
    {
        [, $owner] = $this->createOwner();
        [, $admin] = $this->createAdmin(['settings.manage']);
        $body = ['values' => ['min_withdraw_available_balance' => 10000]];
        $this->assertStatus(403, $this->call('PUT', '/api/v1/admin/settings/wallet', $body, $admin));
        $r = $this->call('PUT', '/api/v1/owner/settings/wallet', $body, $owner);
        $this->assertStatus(422, $r);
        $this->assertSame('confirmation_required', $this->json($r)['code']);
        $this->assertStatus(422, $this->call('PUT', '/api/v1/owner/settings/wallet', $body + ['confirm_password' => 'wrong-password'], $owner));
        $ok = $this->call('PUT', '/api/v1/owner/settings/wallet', $body + ['confirm_password' => 'OwnerPass12345'], $owner);
        $this->assertStatus(200, $ok);
        $this->assertSame(10000, $this->json($ok)['data']['values']['min_withdraw_available_balance']);
        $audit = $this->db->one("SELECT * FROM audit_logs WHERE action = 'settings.updated' ORDER BY id DESC LIMIT 1");
        $this->assertStringContainsString('10000', $audit['after_json']);
        // changed configuration takes effect
        $u = $this->createUser(['card_number_enc' => 'v1:x', 'card_confirmed_at' => '2026-01-01 00:00:00', 'card_masked' => 'x', 'card_holder' => 'A']);
        $this->fund($u, 9000);
        $this->assertSame('balance_too_low', $this->json($this->call('POST', '/api/v1/withdrawals', ['amount' => 25000], $this->userToken($u), $this->idem()))['code']);
    }

    public function testAllowlistTypesAndBusinessConstraints(): void
    {
        [, $owner] = $this->createOwner();
        $pw = ['confirm_password' => 'OwnerPass12345'];
        $this->assertStatus(422, $this->call('PUT', '/api/v1/owner/settings/wallet', ['values' => ['unknown_key' => 1]] + $pw, $owner));
        $this->assertStatus(422, $this->call('PUT', '/api/v1/owner/settings/wallet', ['values' => ['destination_policy' => 'anything']] + $pw, $owner));
        $this->assertStatus(422, $this->call('PUT', '/api/v1/owner/settings/fees', ['values' => ['default_platform_fee_bps' => 5000]] + $pw, $owner));
        $this->assertStatus(422, $this->call('PUT', '/api/v1/owner/settings/firebase', ['values' => ['credentials_path' => KZ_ROOT . '/public/firebase.json']] + $pw, $owner));
        $this->assertStatus(404, $this->call('GET', '/api/v1/owner/settings/nope', [], $owner));
        $this->assertStatus(200, $this->call('PUT', '/api/v1/owner/settings/fees', ['values' => ['default_platform_fee_bps' => 1200]] + $pw, $owner));
        $this->assertSame(1200, $this->makeRoom(['entry_fee' => 10000])['platform_fee_bps']);
    }

    public function testSecretsMaskedAndNotOverwrittenByMask(): void
    {
        [, $owner] = $this->createOwner();
        $pw = ['confirm_password' => 'OwnerPass12345'];
        $this->call('PUT', '/api/v1/owner/settings/smtp', ['values' => ['host' => 'smtp.example.com', 'port' => 587, 'password' => 'S3cretSmtp!']] + $pw, $owner);
        $g = $this->json($this->call('GET', '/api/v1/owner/settings/smtp', [], $owner))['data'];
        $this->assertSame('********', $g['values']['password']);
        $raw = $this->db->value("SELECT value_json FROM settings WHERE group_name = 'smtp'");
        $this->assertStringNotContainsString('S3cretSmtp!', $raw, 'secret encrypted at rest');
        $this->call('PUT', '/api/v1/owner/settings/smtp', ['values' => ['password' => '********', 'host' => 'smtp2.example.com']] + $pw, $owner);
        $this->assertSame('S3cretSmtp!', $this->app->get(\App\Services\SettingsService::class)->get('smtp.password'));
        $this->assertStringNotContainsString('S3cretSmtp!', json_encode($this->db->all('SELECT * FROM audit_logs')));
    }

    public function testAdminSettingsManageLimitedToNonSensitiveGroups(): void
    {
        [, $admin] = $this->createAdmin(['settings.manage']);
        $this->assertStatus(200, $this->call('PUT', '/api/v1/admin/settings/app', ['values' => ['name' => 'KILLZONE IR']], $admin));
        $all = $this->json($this->call('GET', '/api/v1/admin/settings', [], $admin))['data'];
        $this->assertArrayNotHasKey('smtp', $all);
        $this->assertStatus(403, $this->call('GET', '/api/v1/admin/settings/smtp', [], $admin));
        $this->assertStatus(403, $this->call('PUT', '/api/v1/owner/modules', ['values' => ['rooms' => false], 'confirm_password' => 'x'], $admin));
    }

    public function testModuleSwitchesAndMaintenanceMode(): void
    {
        [, $owner] = $this->createOwner();
        $r = $this->call('PUT', '/api/v1/owner/modules', ['values' => ['tickets' => false], 'confirm_password' => 'OwnerPass12345'], $owner);
        $this->assertStatus(200, $r);
        $this->assertFalse($this->json($r)['data']['values']['tickets']);
        $u = $this->createUser();
        $t = $this->userToken($u);
        $cat = (int) $this->db->value('SELECT id FROM ticket_categories LIMIT 1');
        $this->assertStatus(503, $this->call('POST', '/api/v1/tickets', ['category_id' => $cat, 'title' => 'abc', 'body' => 'x'], $t));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action = 'owner.modules_changed'"));
        // maintenance: users blocked, staff continue
        $this->call('PUT', '/api/v1/owner/settings/maintenance', ['values' => ['enabled' => true], 'confirm_password' => 'OwnerPass12345'], $owner);
        $m = $this->call('GET', '/api/v1/me', [], $t);
        $this->assertStatus(503, $m);
        $this->assertSame('maintenance', $this->json($m)['code']);
        $this->assertStatus(200, $this->call('GET', '/api/v1/admin/me', [], $owner));
    }

    public function testWebInstallerOneTimeAndCronHttpToken(): void
    {
        $this->db->run('DELETE FROM admins');
        @unlink(sys_get_temp_dir() . '/kz-test/private/installed.lock');
        $body = ['owner_username' => 'boss', 'owner_password' => 'VeryStrongPass2026', 'owner_email' => 'boss@example.com'];
        $this->assertStatus(403, $this->call('POST', '/api/v1/install', $body, null, ['X-Install-Token' => 'wrong-token-wrong-token']));
        $this->assertStatus(422, $this->call('POST', '/api/v1/install', ['owner_password' => 'short'] + $body, null, ['X-Install-Token' => 'test-install-token-0123456789']));
        $ok = $this->call('POST', '/api/v1/install', $body, null, ['X-Install-Token' => 'test-install-token-0123456789']);
        $this->assertStatus(201, $ok);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM admins WHERE is_owner = 1'));
        $this->assertStatus(409, $this->call('POST', '/api/v1/install', $body, null, ['X-Install-Token' => 'test-install-token-0123456789']));
        $login = $this->call('POST', '/api/v1/admin/auth/login', ['username' => 'boss', 'password' => 'VeryStrongPass2026']);
        $this->assertSame('owner', $this->json($login)['data']['account']['type']);
        $this->assertStringStartsWith('$argon2id$', (string) $this->db->value("SELECT password_hash FROM admins WHERE username = 'boss'"));
        @unlink(sys_get_temp_dir() . '/kz-test/private/installed.lock');

        $this->assertStatus(403, $this->call('POST', '/api/v1/cron/run'));
        $c = $this->call('POST', '/api/v1/cron/run?tasks=rooms,cleanup', [], null, ['X-Cron-Token' => 'test-cron-token-0123456789']);
        $this->assertStatus(200, $c);
        $this->assertArrayHasKey('rooms', $this->json($c)['data']['result']);
    }
}
