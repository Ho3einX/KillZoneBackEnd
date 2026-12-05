<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Factory;
use Tests\TestCase;

final class AuditTest extends TestCase
{
    use Factory;

    public function testAuditLogFiltersPaginationAndPermissions(): void
    {
        [$owner, $ownerTok] = $this->createOwner();
        [, $noAudit] = $this->createAdmin(['users.view']);
        [, $auditor] = $this->createAdmin(['audit.view']);
        $this->makeRoom();
        $this->makeRoom();
        $this->assertStatus(403, $this->call('GET', '/api/v1/admin/audit-logs', [], $noAudit));
        $r = $this->json($this->call('GET', '/api/v1/admin/audit-logs?action=rooms.&per_page=1', [], $auditor))['data'];
        $this->assertSame(1, count($r['items']));
        $this->assertGreaterThanOrEqual(2, $r['pagination']['total']);
        $this->assertStringStartsWith('rooms.', $r['items'][0]['action']);
        $this->assertArrayHasKey('after', $r['items'][0]);
        $this->assertStatus(422, $this->call('GET', '/api/v1/admin/audit-logs?per_page=500', [], $ownerTok));
    }

    public function testAuditEntriesCarryRequestIdIpAndRedactSecrets(): void
    {
        [, $ownerTok] = $this->createOwner();
        $resp = $this->call('PUT', '/api/v1/owner/settings/smtp', ['values' => ['password' => 'TopSecret99'], 'confirm_password' => 'OwnerPass12345'], $ownerTok);
        $rid = $this->json($resp)['request_id'];
        $row = $this->db->one("SELECT * FROM audit_logs WHERE action = 'settings.updated' ORDER BY id DESC LIMIT 1");
        $this->assertSame($rid, $row['request_id']);
        $this->assertSame('203.0.113.10', $row['ip']);
        $this->assertStringNotContainsString('TopSecret99', (string) $row['after_json']);
    }

    public function testSecurityEventsLoginAttemptsAndOwnerSurfacing(): void
    {
        [$owner, $ownerTok] = $this->createOwner();
        [, $sec] = $this->createAdmin(['security.view']);
        $this->call('POST', '/api/v1/admin/auth/login', ['username' => 'ghost', 'password' => 'nope']);
        $u = $this->createUser();
        $s = $this->sessionFor('user', (int) $u['id']);
        $this->call('POST', '/api/v1/auth/refresh', ['refresh_token' => $s['refresh_token']]);
        $this->call('POST', '/api/v1/auth/refresh', ['refresh_token' => $s['refresh_token']]); // reuse => critical
        $attempts = $this->json($this->call('GET', '/api/v1/admin/login-attempts?account_type=admin&success=0', [], $sec))['data']['items'];
        $this->assertSame('ghost', $attempts[0]['identifier']);
        $this->assertSame('unknown_user', $attempts[0]['reason']);
        $this->assertArrayNotHasKey('password', $attempts[0]);
        $events = $this->json($this->call('GET', '/api/v1/admin/security-events?severity=critical', [], $sec))['data']['items'];
        $this->assertSame('refresh_token_reuse', $events[0]['type']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/security-events/' . $events[0]['id'] . '/acknowledge', [], $sec));
        $owners = $this->json($this->call('GET', '/api/v1/admin/notifications', [], $ownerTok))['data']['items'];
        $this->assertSame('security_alert', $owners[0]['type']);
        $this->assertPersian($owners[0]['body']);
        // no secrets anywhere in security tables
        $dump = json_encode($this->db->all('SELECT * FROM security_events')) . json_encode($this->db->all('SELECT * FROM login_attempts'));
        $this->assertStringNotContainsString($s['refresh_token'], $dump);
        $this->assertStringNotContainsString('nope', $dump);
    }

    public function testApplicationLogRedaction(): void
    {
        $logger = $this->app->get(\App\Core\Logger::class);
        $red = \App\Core\Logger::redact(['password' => 'x', 'nested' => ['refresh_token' => 'y', 'ok' => 'card 6037991234567890 here'], 'otp' => '123456']);
        $this->assertSame('[REDACTED]', $red['password']);
        $this->assertSame('[REDACTED]', $red['nested']['refresh_token']);
        $this->assertSame('[REDACTED]', $red['otp']);
        $this->assertStringNotContainsString('6037991234567890', $red['nested']['ok']);
        $logger->error('test_event', ['password' => 'hunter2']);
        $file = sys_get_temp_dir() . '/kz-test/logs/app-' . \App\Core\Clock::now()->format('Y-m-d') . '.log';
        $this->assertStringNotContainsString('hunter2', (string) file_get_contents($file));
    }
}
