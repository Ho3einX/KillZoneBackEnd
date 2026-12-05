<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Mail\ArrayMailer;
use Tests\Factory;
use Tests\TestCase;

final class AdminRbacUsersTest extends TestCase
{
    use Factory;

    public function testOwnerCreatesAdminWithEmailedRandomCredentials(): void
    {
        [, $ownerTok] = $this->createOwner();
        $roleId = (int) $this->db->value("SELECT id FROM roles WHERE slug = 'support-admin'");
        $r = $this->call('POST', '/api/v1/owner/admins', ['email' => 'staff@example.com', 'role_id' => $roleId], $ownerTok);
        $this->assertStatus(201, $r);
        $d = $this->json($r)['data'];
        $this->assertMatchesRegularExpression('/^adm_[a-z0-9]{8}$/', $d['username']);
        $this->assertTrue($d['must_change_password']);
        $this->assertContains('tickets.reply', $d['permissions']);

        $mail = ArrayMailer::last('staff@example.com');
        $this->assertNotNull($mail);
        preg_match('/رمز عبور موقت: (\S+)/u', $mail['body'], $m);
        $password = $m[1];
        $this->assertGreaterThanOrEqual(16, strlen($password));
        // plaintext never persisted
        $row = $this->db->one('SELECT * FROM admins WHERE username = ?', [$d['username']]);
        $this->assertStringNotContainsString($password, json_encode($row));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM audit_logs WHERE after_json LIKE ? OR meta_json LIKE ?', ['%' . $password . '%', '%' . $password . '%']));
        $this->assertTrue(password_verify($password, $row['password_hash']));
        // can log in, must change password before anything else
        $login = $this->call('POST', '/api/v1/admin/auth/login', ['username' => $d['username'], 'password' => $password]);
        $this->assertStatus(200, $login);
        $tok = $this->json($login)['data']['tokens']['access_token'];
        $this->assertStatus(403, $this->call('GET', '/api/v1/admin/users', [], $tok));
    }

    public function testAdminCreationRolledBackWhenSmtpFails(): void
    {
        [, $ownerTok] = $this->createOwner();
        ArrayMailer::$fail = true;
        $r = $this->call('POST', '/api/v1/owner/admins', ['email' => 'x@example.com'], $ownerTok);
        $this->assertStatus(503, $r);
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM admins WHERE email = 'x@example.com'"));
    }

    public function testAdminsCannotManageAdminsOrOwner(): void
    {
        [$owner, $ownerTok] = $this->createOwner();
        [$admin, $adminTok] = $this->createAdmin(['users.view', 'admins.manage', 'settings.manage']);
        // owner-only permission is never effective for an admin
        $this->assertNotContains('admins.manage', $this->json($this->call('GET', '/api/v1/admin/me', [], $adminTok))['data']['permissions']);
        $this->assertStatus(403, $this->call('POST', '/api/v1/owner/admins', ['email' => 'y@example.com'], $adminTok));
        $this->assertStatus(403, $this->call('POST', '/api/v1/owner/roles', ['name' => 'Self', 'permissions' => ['users.status']], $adminTok));
        $this->assertStatus(403, $this->call('POST', '/api/v1/owner/admins/' . $owner['public_id'] . '/disable', [], $adminTok));
        // even the owner endpoint refuses to touch the owner record
        $this->assertStatus(403, $this->call('POST', '/api/v1/owner/admins/' . $owner['public_id'] . '/disable', [], $ownerTok));
        $this->assertStatus(403, $this->call('POST', '/api/v1/owner/admins/' . $owner['public_id'] . '/reset-password', [], $ownerTok));
        // owner-only permission cannot be put into a role
        $r = $this->call('POST', '/api/v1/owner/roles', ['name' => 'Escalate', 'permissions' => ['admins.manage']], $ownerTok);
        $this->assertStatus(422, $r);
        // second owner impossible at DB level
        $this->expectException(\PDOException::class);
        $this->db->run("UPDATE admins SET is_owner = 1, owner_flag = 1 WHERE id = ?", [$admin['id']]);
    }

    public function testDisablingAdminRevokesSessionsImmediately(): void
    {
        [, $ownerTok] = $this->createOwner();
        [$admin, $adminTok] = $this->createAdmin(['users.view']);
        $this->assertStatus(200, $this->call('GET', '/api/v1/admin/users', [], $adminTok));
        $this->assertStatus(200, $this->call('POST', '/api/v1/owner/admins/' . $admin['public_id'] . '/disable', [], $ownerTok));
        $this->assertStatus(401, $this->call('GET', '/api/v1/admin/users', [], $adminTok));
        $this->assertStatus(401, $this->call('POST', '/api/v1/admin/auth/login', ['username' => $admin['username'], 'password' => 'AdminPass12345']));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action = 'owner.admin_disabled'"));
    }

    public function testOwnerResetPasswordForcesChange(): void
    {
        [, $ownerTok] = $this->createOwner();
        [$admin, $adminTok] = $this->createAdmin(['users.view']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/owner/admins/' . $admin['public_id'] . '/reset-password', [], $ownerTok));
        $this->assertSame(1, (int) $this->db->value('SELECT must_change_password FROM admins WHERE id = ?', [$admin['id']]));
        $this->assertStatus(401, $this->call('GET', '/api/v1/admin/users', [], $adminTok));
        $this->assertNotNull(ArrayMailer::last($admin['email']));
    }

    public function testPermissionEnforcementPerEndpoint(): void
    {
        [, $viewer] = $this->createAdmin(['users.view']);
        [, $restricter] = $this->createAdmin(['users.view', 'users.restrict']);
        $u = $this->createUser();
        $this->assertStatus(200, $this->call('GET', '/api/v1/admin/users?q=' . urlencode($u['display_name']), [], $viewer));
        $body = ['type' => 'join_rooms', 'reason' => 'abuse in rooms'];
        $this->assertStatus(403, $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/restrictions', $body, $viewer));
        $this->assertStatus(403, $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/status', ['status' => 'banned', 'reason' => 'x x x'], $restricter));
        $r = $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/restrictions', $body, $restricter);
        $this->assertStatus(201, $r);
        $rid = $this->json($r)['data']['id'];
        // duplicate active restriction rejected
        $this->assertStatus(409, $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/restrictions', $body, $restricter));
        // user sees own restriction and a notification
        $ut = $this->userToken($u);
        $mine = $this->json($this->call('GET', '/api/v1/me/restrictions', [], $ut))['data']['items'];
        $this->assertSame('join_rooms', $mine[0]['type']);
        $this->assertPersian($mine[0]['type_label']);
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM notifications WHERE recipient_id = ? AND type='restriction_added'", [$u['id']]));
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/restrictions/' . $rid . '/lift', ['reason' => 'ok'], $restricter));
        $this->assertCount(0, $this->json($this->call('GET', '/api/v1/me/restrictions', [], $ut))['data']['items']);
        // a user token cannot reach admin endpoints at all
        $this->assertStatus(403, $this->call('GET', '/api/v1/admin/users', [], $ut));
    }

    public function testBanRevokesUserSessions(): void
    {
        [, $tok] = $this->createAdmin(['users.view', 'users.status']);
        $u = $this->createUser();
        $ut = $this->userToken($u);
        $r = $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/status', ['status' => 'banned', 'reason' => 'cheating'], $tok);
        $this->assertStatus(200, $r);
        $this->assertStatus(401, $this->call('GET', '/api/v1/me', [], $ut));
        $s = $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/status', ['status' => 'temporarily_suspended', 'reason' => 'x x x'], $tok);
        $this->assertStatus(422, $s);
    }

    public function testProfileUpdateMassAssignmentBlocked(): void
    {
        $u = $this->createUser();
        $t = $this->userToken($u);
        $r = $this->call('PATCH', '/api/v1/me', ['display_name' => 'NewName', 'score' => 99999, 'status' => 'active'], $t);
        $this->assertStatus(422, $r);
        $this->assertArrayHasKey('score', $this->json($r)['errors']);
        $ok = $this->call('PATCH', '/api/v1/me', ['display_name' => 'نام جدید'], $t);
        $this->assertStatus(200, $ok);
        $this->assertSame('نام جدید', $this->json($ok)['data']['display_name']);
        $this->assertSame(0, (int) $this->db->value('SELECT score FROM users WHERE id = ?', [$u['id']]));
        $this->assertStatus(422, $this->call('PUT', '/api/v1/me/avatar', ['avatar' => '../../etc/passwd'], $t));
        $this->assertStatus(200, $this->call('PUT', '/api/v1/me/avatar', ['avatar' => 'avatar_05'], $t));
    }

    public function testPublicProfilePrivacyFiltering(): void
    {
        $u = $this->createUser(['score' => 450, 'card_masked' => '603799******1234']);
        $viewer = $this->createUser();
        $vt = $this->userToken($viewer);
        $p = $this->json($this->call('GET', '/api/v1/users/' . $u['public_id'] . '/profile', [], $vt))['data'];
        $this->assertSame(450, $p['score']);
        $this->assertArrayNotHasKey('codm_uid', $p, 'CODM UID hidden by default');
        foreach (['email', 'phone', 'card_masked', 'bank_card', 'ip', 'sessions', 'status_reason'] as $k) {
            $this->assertArrayNotHasKey($k, $p);
        }
        $json = json_encode($p);
        $this->assertStringNotContainsString($u['email'], $json);
        $this->assertStringNotContainsString($u['phone'], $json);

        $ut = $this->userToken($u);
        $this->assertStatus(200, $this->call('PUT', '/api/v1/me/privacy', ['show_codm_uid' => true, 'show_score' => false, 'show_join_date' => false], $ut));
        $p = $this->json($this->call('GET', '/api/v1/users/' . $u['public_id'] . '/profile', [], $vt))['data'];
        $this->assertSame($u['codm_uid'], $p['codm_uid']);
        $this->assertArrayNotHasKey('score', $p);
        $this->assertArrayNotHasKey('joined_at', $p);
        $this->assertStatus(422, $this->call('PUT', '/api/v1/me/privacy', ['show_email' => true], $ut));
    }

    public function testRoleLifecycleAudited(): void
    {
        [, $ownerTok] = $this->createOwner();
        $r = $this->call('POST', '/api/v1/owner/roles', ['name' => 'Content', 'permissions' => ['banners.manage']], $ownerTok);
        $this->assertStatus(201, $r);
        $id = $this->json($r)['data']['id'];
        $this->assertStatus(200, $this->call('PATCH', '/api/v1/owner/roles/' . $id, ['permissions' => ['banners.manage', 'announcements.manage']], $ownerTok));
        $this->assertStatus(200, $this->call('DELETE', '/api/v1/owner/roles/' . $id, [], $ownerTok));
        $builtin = (int) $this->db->value("SELECT id FROM roles WHERE slug='room-admin'");
        $this->assertStatus(422, $this->call('DELETE', '/api/v1/owner/roles/' . $builtin, [], $ownerTok));
        $this->assertSame(3, (int) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'owner.role_%'"));
    }
}
