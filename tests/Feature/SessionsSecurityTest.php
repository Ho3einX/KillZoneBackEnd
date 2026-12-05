<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Clock;
use Tests\Factory;
use Tests\TestCase;

final class SessionsSecurityTest extends TestCase
{
    use Factory;

    public function testFiveDayRuleForUsers(): void
    {
        $u = $this->createUser();
        Clock::freeze();
        $old = $this->sessionFor('user', (int) $u['id']);   // other device
        Clock::advance('+1 day');
        $cur = $this->sessionFor('user', (int) $u['id']);   // current device, 0 days old

        $list = $this->json($this->call('GET', '/api/v1/sessions', [], $cur['access_token']))['data'];
        $this->assertCount(2, $list['items']);
        $this->assertFalse($list['can_revoke_others']);

        $r = $this->call('DELETE', '/api/v1/sessions/' . $old['session_id'], [], $cur['access_token']);
        $this->assertStatus(403, $r);
        $this->assertSame('session_too_young', $this->json($r)['code']);
        $this->assertPersian($this->json($r)['message']);
        $this->assertStatus(403, $this->call('POST', '/api/v1/sessions/revoke-others', [], $cur['access_token']));
        $this->assertStatus(403, $this->call('POST', '/api/v1/auth/logout-all', [], $cur['access_token']));

        // 4 days 23 hours: still not five FULL days
        Clock::advance('+4 days 23 hours');
        $cur = $this->refreshAccess($cur);
        $this->assertStatus(403, $this->call('DELETE', '/api/v1/sessions/' . $old['session_id'], [], $cur['access_token']));

        Clock::advance('+1 hour');
        $cur = $this->refreshAccess($cur);
        $this->assertStatus(200, $this->call('DELETE', '/api/v1/sessions/' . $old['session_id'], [], $cur['access_token']));
        $this->assertNotNull($this->db->value('SELECT revoked_at FROM sessions WHERE id = ?', [$old['session_id']]));
    }

    private function refreshAccess(array $s): array
    {
        $r = $this->call('POST', '/api/v1/auth/refresh', ['refresh_token' => $s['refresh_token']]);
        $this->assertStatus(200, $r);
        return $this->json($r)['data']['tokens'];
    }

    public function testCurrentDeviceLogoutAlwaysAllowed(): void
    {
        $u = $this->createUser();
        $s = $this->sessionFor('user', (int) $u['id']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/auth/logout', [], $s['access_token']));
    }

    public function testCannotRevokeOtherAccountsSession(): void
    {
        $a = $this->createUser();
        $b = $this->createUser();
        Clock::freeze();
        $sa = $this->sessionFor('user', (int) $a['id']);
        $sb = $this->sessionFor('user', (int) $b['id']);
        Clock::advance('+6 days');
        $sa = $this->refreshAccess($sa);
        $this->assertStatus(404, $this->call('DELETE', '/api/v1/sessions/' . $sb['session_id'], [], $sa['access_token']));
    }

    public function testAdminsAlsoBoundByFiveDayRuleAndOwnerBypass(): void
    {
        [$admin, $adminTok] = $this->createAdmin(['rooms.view']);
        $other = $this->sessionFor('admin', (int) $admin['id']);
        $this->assertStatus(403, $this->call('DELETE', '/api/v1/admin/sessions/' . $other['session_id'], [], $adminTok));

        // Owner, with a brand new session, can revoke any user/admin session immediately.
        [$owner, $ownerTok] = $this->createOwner();
        $r = $this->call('DELETE', '/api/v1/owner/sessions/' . $other['session_id'], [], $ownerTok);
        $this->assertStatus(200, $r);
        $u = $this->createUser();
        $us = $this->sessionFor('user', (int) $u['id']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/owner/sessions/revoke-account', ['account_type' => 'user', 'account_id' => $u['public_id']], $ownerTok));
        $this->assertStatus(401, $this->call('GET', '/api/v1/sessions', [], $us['access_token']));
        // Owner can also revoke own other sessions without waiting
        $ownerOther = $this->sessionFor('admin', (int) $owner['id']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/sessions/revoke-others', [], $ownerTok));
        $this->assertNotNull($this->db->value('SELECT revoked_at FROM sessions WHERE id = ?', [$ownerOther['session_id']]));
        // non-owner admin cannot use owner endpoints
        [, $tok2] = $this->createAdmin(['users.view']);
        $this->assertStatus(403, $this->call('DELETE', '/api/v1/owner/sessions/' . $us['session_id'], [], $tok2));
        $this->assertGreaterThan(0, (int) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action = 'owner.session_revoked'"));
    }

    public function testIpBlockAndUnblock(): void
    {
        [, $ownerTok] = $this->createOwner();
        $r = $this->call('POST', '/api/v1/owner/ip-blocks', ['ip' => '198.51.100.50', 'reason' => 'abuse test', 'expires_at' => null], $ownerTok);
        $this->assertStatus(201, $r);
        $id = $this->json($r)['data']['id'];

        $blocked = $this->call('GET', '/api/v1/system/info', [], null, [], ['REMOTE_ADDR' => '198.51.100.50']);
        $this->assertStatus(403, $blocked);
        $this->assertSame('ip_blocked', $this->json($blocked)['code']);
        $this->assertStatus(200, $this->call('GET', '/api/v1/system/info', [], null, [], ['REMOTE_ADDR' => '198.51.100.51']));

        $list = $this->json($this->call('GET', '/api/v1/owner/ip-blocks?active=1', [], $ownerTok))['data'];
        $this->assertSame('abuse test', $list['items'][0]['reason']);

        $this->assertStatus(200, $this->call('DELETE', '/api/v1/owner/ip-blocks/' . $id, ['reason' => 'ok'], $ownerTok));
        $this->assertStatus(200, $this->call('GET', '/api/v1/system/info', [], null, [], ['REMOTE_ADDR' => '198.51.100.50']));

        // cannot block yourself
        $self = $this->call('POST', '/api/v1/owner/ip-blocks', ['ip' => '203.0.113.10', 'reason' => 'self'], $ownerTok);
        $this->assertStatus(422, $self);
        // temporary block expires
        Clock::freeze();
        $this->call('POST', '/api/v1/owner/ip-blocks', ['ip' => '198.51.100.60', 'reason' => 'temp', 'expires_at' => Clock::now()->modify('+10 minutes')->format(DATE_ATOM)], $ownerTok);
        $this->assertStatus(403, $this->call('GET', '/api/v1/system/info', [], null, [], ['REMOTE_ADDR' => '198.51.100.60']));
        Clock::advance('+11 minutes');
        $this->assertStatus(200, $this->call('GET', '/api/v1/system/info', [], null, [], ['REMOTE_ADDR' => '198.51.100.60']));
    }

    public function testAutoBlockIsRiskAwareAndTemporary(): void
    {
        $this->setting('ip_protection', ['failure_threshold' => 6, 'distinct_identifier_threshold' => 3, 'block_minutes' => 30]);
        $this->setting('admin_security', ['max_failures' => 100]);
        $ip = ['REMOTE_ADDR' => '198.51.100.77'];
        // shared NAT: many failures for ONE username -> no IP block (username lockout handles it)
        for ($i = 0; $i < 7; $i++) {
            $this->call('POST', '/api/v1/admin/auth/login', ['username' => 'same_user', 'password' => 'x'], null, [], $ip);
        }
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM ip_blocks'));
        // credential stuffing across usernames -> temporary block
        foreach (['u1', 'u2', 'u3'] as $u) {
            $this->call('POST', '/api/v1/admin/auth/login', ['username' => $u, 'password' => 'x'], null, [], $ip);
        }
        $row = $this->db->one('SELECT * FROM ip_blocks WHERE ip = ?', ['198.51.100.77']);
        $this->assertNotNull($row);
        $this->assertSame('auto', $row['source']);
        $this->assertNotNull($row['expires_at'], 'auto blocks are never permanent');
        $this->assertStatus(403, $this->call('GET', '/api/v1/system/info', [], null, [], $ip));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM security_events WHERE type='ip_auto_blocked'"));
    }

    public function testRateLimitMiddleware(): void
    {
        $this->setting('rate_limits', ['public' => [3, 60]]);
        for ($i = 0; $i < 3; $i++) {
            $this->assertStatus(200, $this->call('GET', '/api/v1/system/info'));
        }
        $r = $this->call('GET', '/api/v1/system/info');
        $this->assertStatus(429, $r);
        $this->assertArrayHasKey('Retry-After', $r->headers);
        $this->assertPersian($this->json($r)['message']);
        // other client unaffected
        $this->assertStatus(200, $this->call('GET', '/api/v1/system/info', [], null, [], ['REMOTE_ADDR' => '192.0.2.200']));
    }

    public function testSpoofedForwardedForIgnoredForRateLimit(): void
    {
        $this->setting('rate_limits', ['public' => [2, 60]]);
        for ($i = 0; $i < 2; $i++) {
            $this->call('GET', '/api/v1/system/info', [], null, ['X-Forwarded-For' => '1.1.1.' . $i]);
        }
        $r = $this->call('GET', '/api/v1/system/info', [], null, ['X-Forwarded-For' => '9.9.9.9']);
        $this->assertStatus(429, $r);
    }
}
