<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Factory;
use Tests\TestCase;

/**
 * Happy-path smoke coverage: together with the module tests, every route in
 * the API is exercised successfully at least once. (The module tests hold the
 * business-rule assertions; these check the endpoints respond correctly and
 * keep their envelope.) Run with KZ_DOCS_CAPTURE=1 to refresh docs/examples.json.
 */
final class EndpointCoverageTest extends TestCase
{
    use Factory;

    private function ok(int $status, string $method, string $path, array $body = [], ?string $token = null, array $headers = []): array
    {
        $r = $this->call($method, $path, $body, $token, $headers);
        $this->assertStatus($status, $r);
        $j = $this->json($r);
        $this->assertTrue($j['success']);
        $this->assertPersian($j['message']);
        return $j['data'] ?? [];
    }

    public function testAdminsRolesEndpoints(): void
    {
        [, $owner] = $this->createOwner();
        $roles = $this->ok(200, 'GET', '/api/v1/owner/roles', [], $owner)['items'];
        $this->assertNotEmpty($roles);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/owner/permissions', [], $owner)['items']);
        $admin = $this->ok(201, 'POST', '/api/v1/owner/admins', ['email' => 'staff1@example.com'], $owner);
        $this->assertArrayHasKey('items', $this->ok(200, 'GET', '/api/v1/owner/admins', [], $owner));
        $this->assertSame($admin['id'], $this->ok(200, 'GET', "/api/v1/owner/admins/{$admin['id']}", [], $owner)['id']);
        $this->ok(200, 'PATCH', "/api/v1/owner/admins/{$admin['id']}", ['role_id' => $roles[0]['id']], $owner);
        $this->ok(200, 'POST', "/api/v1/owner/admins/{$admin['id']}/disable", [], $owner);
        $this->ok(200, 'POST', "/api/v1/owner/admins/{$admin['id']}/enable", [], $owner);
    }

    public function testAdminAuthEndpoints(): void
    {
        [$admin] = $this->createAdmin(['rooms.view']);
        $login = $this->ok(200, 'POST', '/api/v1/admin/auth/login', ['username' => $admin['username'], 'password' => 'AdminPass12345', 'device_name' => 'Laptop']);
        $tokens = $this->ok(200, 'POST', '/api/v1/admin/auth/refresh', ['refresh_token' => $login['tokens']['refresh_token']])['tokens'];
        $this->ok(200, 'POST', '/api/v1/admin/auth/logout', [], $tokens['access_token']);
        $this->assertStatus(401, $this->call('GET', '/api/v1/admin/me', [], $tokens['access_token']));

        $r = $this->call('POST', '/api/v1/admin/auth/forgot-password', ['username' => $admin['username']]);
        $this->assertStatus(404, $r);
        $this->assertPersian($this->json($r)['message']);

        [, $owner] = $this->createOwner();
        $this->ok(200, 'POST', '/api/v1/admin/auth/logout-all', [], $owner);
    }

    public function testSessionEndpoints(): void
    {
        $this->setting('sessions', ['min_age_days_to_revoke_others' => 0]);
        $u = $this->createUser();
        $this->sessionFor('user', (int) $u['id']);
        $cur = $this->userToken($u);
        $this->assertSame(1, $this->ok(200, 'POST', '/api/v1/sessions/revoke-others', [], $cur)['revoked']);
        $this->ok(200, 'POST', '/api/v1/auth/logout-all', [], $cur);

        [$ownerRow, $owner] = $this->createOwner();
        $other = $this->sessionFor('admin', (int) $ownerRow['id']);
        $items = $this->ok(200, 'GET', '/api/v1/admin/sessions', [], $owner)['items'];
        $this->assertGreaterThanOrEqual(2, count($items));
        $this->ok(200, 'PUT', '/api/v1/admin/sessions/current/push-token', ['push_token' => 'fcm-token-abc'], $owner);
        $this->ok(200, 'DELETE', '/api/v1/admin/sessions/' . $other['session_id'], [], $owner);
        $u2 = $this->createUser();
        $this->userToken($u2);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/owner/sessions?account_type=user&account_id=' . $u2['public_id'], [], $owner)['items']);
    }

    public function testUsersAndWalletReadEndpoints(): void
    {
        [, $owner] = $this->createOwner();
        $u = $this->createUser();
        $tok = $this->userToken($u);
        $this->fund($u, 30000);
        $this->assertSame($u['public_id'], $this->ok(200, 'GET', '/api/v1/me', [], $tok)['id']);
        $this->assertSame(30000, $this->ok(200, 'GET', '/api/v1/wallet', [], $tok)['available']);
        $this->ok(200, 'GET', "/api/v1/admin/users/{$u['public_id']}", [], $owner);
        $this->ok(201, 'POST', "/api/v1/admin/users/{$u['public_id']}/restrictions", ['type' => 'join_rooms', 'reason' => 'آزمایشی'], $owner);
        $this->assertCount(1, $this->ok(200, 'GET', "/api/v1/admin/users/{$u['public_id']}/restrictions", [], $owner)['items']);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/admin/restriction-types', [], $owner)['items']);
        $this->ok(200, 'GET', "/api/v1/admin/users/{$u['public_id']}/wallet", [], $owner);
        $this->ok(200, 'GET', '/api/v1/admin/finance/report', [], $owner);
    }

    public function testDepositWithdrawalCardAndHomeEndpoints(): void
    {
        [$ownerRow, $owner] = $this->createOwner();
        $this->app->get(\App\Modules\Notifications\NotificationService::class)->notifyAdmin((int) $ownerRow['id'], 'room_codes_exhausted');
        $u = $this->createUser();
        $tok = $this->userToken($u);
        $this->ok(200, 'GET', '/api/v1/deposits/info', [], $tok);
        $dep = $this->ok(201, 'POST', '/api/v1/deposits', ['amount' => 50000, 'transfer_reference' => 'TRX-777001', 'receipt_file_id' => $this->receipt($u)], $tok, $this->idem());
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/deposits', [], $tok)['items']);
        $this->assertSame($dep['id'], $this->ok(200, 'GET', "/api/v1/deposits/{$dep['id']}", [], $tok)['id']);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/admin/deposits?status=pending', [], $owner)['items']);
        $this->ok(200, 'GET', "/api/v1/admin/deposits/{$dep['id']}", [], $owner);

        // staff notifications created by the new deposit
        $this->ok(200, 'GET', '/api/v1/admin/notifications/unread-count', [], $owner);
        $notes = $this->ok(200, 'GET', '/api/v1/admin/notifications', [], $owner)['items'];
        $this->assertNotEmpty($notes);
        $this->ok(200, 'POST', "/api/v1/admin/notifications/{$notes[0]['id']}/read", [], $owner);
        $this->ok(200, 'POST', '/api/v1/admin/notifications/read-all', [], $owner);

        $this->ok(200, 'POST', "/api/v1/admin/deposits/{$dep['id']}/approve", [], $owner, $this->idem());
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/home/latest-deposits?limit=5', [], $tok)['items']);
        $this->ok(200, 'GET', '/api/v1/home/top-players', [], $tok);
        $this->makeRoom();
        $this->ok(200, 'GET', '/api/v1/home/rooms', [], $tok);

        // card: first registration, then a change request rejected by staff
        $this->ok(200, 'POST', '/api/v1/wallet/card', ['card_number' => '4111111111111111', 'card_holder' => 'علی رضایی', 'confirm' => true], $tok);
        $this->ok(200, 'POST', '/api/v1/wallet/card', ['card_number' => '5555555555554444', 'card_holder' => 'علی رضایی', 'confirm' => true], $tok);
        $req = $this->ok(200, 'GET', '/api/v1/admin/card-requests?status=pending', [], $owner)['items'][0];
        $this->ok(200, 'POST', "/api/v1/admin/card-requests/{$req['id']}/reject", ['reason' => 'مدارک ناقص'], $owner);

        $wd = $this->ok(201, 'POST', '/api/v1/withdrawals', ['amount' => 20001], $tok, $this->idem());
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/withdrawals', [], $tok)['items']);
        $this->assertSame($wd['id'], $this->ok(200, 'GET', "/api/v1/admin/withdrawals/{$wd['id']}", [], $owner)['id']);
    }

    public function testOwnerSettingsAndSeasonEndpoints(): void
    {
        [, $owner] = $this->createOwner();
        $this->ok(200, 'GET', '/api/v1/owner/modules', [], $owner);
        $this->assertArrayHasKey('wallet', $this->ok(200, 'GET', '/api/v1/owner/settings', [], $owner));
        $this->ok(200, 'GET', '/api/v1/admin/settings/app', [], $owner);
        $this->ok(200, 'POST', '/api/v1/owner/smtp/test', ['email' => 'owner@example.com'], $owner);
        $this->ok(200, 'GET', '/api/v1/owner/seasons/config', [], $owner);
        $this->ok(200, 'PUT', '/api/v1/owner/seasons/config', ['length_days' => 30, 'auto_rollover' => true], $owner);
        $this->ok(200, 'GET', '/api/v1/seasons', [], $owner);
    }

    public function testAnnouncementsAndBannersEndpoints(): void
    {
        [$ownerRow, $owner] = $this->createOwner();
        $a = $this->ok(201, 'POST', '/api/v1/admin/announcements', ['title' => 'به‌روزرسانی', 'body' => 'نسخه جدید منتشر شد.'], $owner);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/admin/announcements', [], $owner)['items']);
        $this->ok(200, 'PATCH', "/api/v1/admin/announcements/{$a['id']}", ['title' => 'به‌روزرسانی مهم'], $owner);
        $this->ok(200, 'DELETE', "/api/v1/admin/announcements/{$a['id']}", [], $owner);

        $img = $this->imageFile('owner', (int) $ownerRow['id'], 'banner');
        $b = $this->ok(201, 'POST', '/api/v1/admin/banners', ['title' => 'تورنمنت آخر هفته', 'image_file_id' => $img, 'action_type' => 'external_url', 'action_value' => 'https://example.com/event'], $owner);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/admin/banners', [], $owner)['items']);
        $this->ok(200, 'PATCH', "/api/v1/admin/banners/{$b['id']}", ['sort_order' => 2], $owner);
        $this->ok(200, 'DELETE', "/api/v1/admin/banners/{$b['id']}", [], $owner);
    }

    public function testRankingsAndBadgesEndpoints(): void
    {
        [, $owner] = $this->createOwner();
        $u = $this->createUser();
        $tok = $this->userToken($u);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/rankings/tiers', [], $tok)['items']);
        $this->ok(200, 'POST', "/api/v1/admin/users/{$u['public_id']}/score", ['delta' => 40, 'reason' => 'جبران خطای داوری'], $owner, $this->idem());
        $this->assertNotEmpty($this->ok(200, 'GET', "/api/v1/admin/users/{$u['public_id']}/score-history", [], $owner)['items']);

        $badge = $this->ok(201, 'POST', '/api/v1/admin/badges', ['name' => 'Champion', 'description' => 'قهرمان فصل'], $owner);
        $this->ok(200, 'PATCH', "/api/v1/admin/badges/{$badge['id']}", ['description' => 'قهرمان فصل اول'], $owner);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/admin/badges', [], $owner)['items']);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/badges', [], $tok)['items']);
        $this->ok(201, 'POST', "/api/v1/admin/users/{$u['public_id']}/badges", ['badge_id' => $badge['id'], 'reason' => 'قهرمانی'], $owner);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/me/badges', [], $tok)['items']);
    }

    public function testAdminRoomLifecycleEndpoints(): void
    {
        [, $owner] = $this->createOwner();
        $room = $this->makeRoom(['player_capacity' => 10], false);
        $this->ok(200, 'POST', "/api/v1/admin/rooms/{$room['id']}/publish", [], $owner);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/admin/rooms', [], $owner)['items']);
        $this->ok(200, 'GET', "/api/v1/admin/rooms/{$room['id']}", [], $owner);

        $u1 = $this->createUser();
        $u2 = $this->createUser();
        $u3 = $this->createUser();
        $this->ok(201, 'POST', "/api/v1/rooms/{$room['id']}/register", [], $this->userToken($u1), $this->idem());
        $this->ok(201, 'POST', "/api/v1/rooms/{$room['id']}/register", [], $this->userToken($u2), $this->idem());
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/me/rooms', [], $this->userToken($u1))['items']);
        $this->ok(200, 'GET', "/api/v1/admin/rooms/{$room['id']}/slots", [], $owner);
        $this->assertCount(2, $this->ok(200, 'GET', "/api/v1/admin/rooms/{$room['id']}/participants", [], $owner)['items']);
        $this->ok(201, 'POST', "/api/v1/admin/rooms/{$room['id']}/invitations", ['user_id' => $u3['public_id']], $owner);
        $this->ok(200, 'POST', "/api/v1/admin/rooms/{$room['id']}/participants/{$u2['public_id']}/remove", ['reason' => 'درخواست بازیکن'], $owner, $this->idem());
        $this->ok(200, 'POST', "/api/v1/admin/rooms/{$room['id']}/lock", [], $owner);
        $this->ok(200, 'POST', "/api/v1/admin/rooms/{$room['id']}/start", [], $owner);
        $this->ok(200, 'POST', "/api/v1/admin/rooms/{$room['id']}/complete", [], $owner);
        $this->ok(200, 'GET', "/api/v1/admin/rooms/{$room['id']}/results", [], $owner);
        $this->ok(200, 'GET', "/api/v1/admin/rooms/{$room['id']}/settlements", [], $owner);
    }

    public function testTeamEndpointsIncludingLeaveRequests(): void
    {
        $this->setting('teams', ['post_match_leave_policy' => 'leader_approval']);
        [, $owner] = $this->createOwner();
        $leader = $this->createUser();
        $m1 = $this->createUser();
        $m2 = $this->createUser();
        $lt = $this->userToken($leader);
        $team = $this->ok(201, 'POST', '/api/v1/teams', ['name' => 'Alpha', 'size' => 4], $lt);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/teams', [], $lt)['items']);
        $this->ok(200, 'GET', "/api/v1/teams/{$team['id']}", [], $lt);
        $code = $this->ok(200, 'POST', "/api/v1/teams/{$team['id']}/invite-code/regenerate", [], $lt)['invite_code'];

        $outsider = $this->createUser();
        $this->ok(201, 'POST', '/api/v1/teams/join', ['invite_code' => $code], $this->userToken($outsider));
        $reqs = $this->ok(200, 'GET', "/api/v1/teams/{$team['id']}/join-requests", [], $lt)['items'];
        $this->ok(200, 'POST', "/api/v1/teams/{$team['id']}/join-requests/{$reqs[0]['id']}/reject", [], $lt);
        foreach ([$m1, $m2] as $m) {
            $rid = $this->ok(201, 'POST', '/api/v1/teams/join', ['invite_code' => $code], $this->userToken($m))['request_id'];
            $this->ok(200, 'POST', "/api/v1/teams/{$team['id']}/join-requests/$rid/approve", [], $lt);
        }

        // members play one room with the team, then ask to leave (leader approval policy)
        $room = $this->makeRoom(['team_format' => 'squad', 'player_capacity' => 8]);
        $this->ok(201, 'POST', "/api/v1/rooms/{$room['id']}/invitations", ['team_id' => $team['id'], 'user_id' => $m1['public_id']], $lt);
        $inv = $this->ok(200, 'GET', '/api/v1/room-invitations', [], $this->userToken($m1))['items'][0];
        $this->ok(200, 'POST', "/api/v1/room-invitations/{$inv['id']}/accept", [], $this->userToken($m1), $this->idem());
        $this->ok(201, 'POST', "/api/v1/rooms/{$room['id']}/invitations", ['team_id' => $team['id'], 'user_id' => $m2['public_id']], $lt);
        $inv = $this->ok(200, 'GET', '/api/v1/room-invitations', [], $this->userToken($m2))['items'][0];
        $this->ok(200, 'POST', "/api/v1/room-invitations/{$inv['id']}/accept", [], $this->userToken($m2), $this->idem());
        $this->ok(200, 'POST', "/api/v1/admin/rooms/{$room['id']}/start", [], $owner);
        $this->ok(200, 'POST', "/api/v1/admin/rooms/{$room['id']}/complete", [], $owner);

        $this->assertSame('pending', $this->ok(200, 'POST', "/api/v1/teams/{$team['id']}/leave", [], $this->userToken($m1))['status']);
        $this->assertSame('pending', $this->ok(200, 'POST', "/api/v1/teams/{$team['id']}/leave", [], $this->userToken($m2))['status']);
        $leaves = $this->ok(200, 'GET', "/api/v1/teams/{$team['id']}/leave-requests", [], $lt)['items'];
        $this->assertCount(2, $leaves);
        $this->ok(200, 'POST', "/api/v1/teams/{$team['id']}/leave-requests/{$leaves[0]['id']}/approve", [], $lt);
        $this->ok(200, 'POST', "/api/v1/teams/{$team['id']}/leave-requests/{$leaves[1]['id']}/reject", [], $lt);
    }

    public function testTicketEndpoints(): void
    {
        [, $owner] = $this->createOwner();
        $u = $this->createUser();
        $tok = $this->userToken($u);
        $cats = $this->ok(200, 'GET', '/api/v1/ticket-categories', [], $tok)['items'];
        $t = $this->ok(201, 'POST', '/api/v1/tickets', ['category_id' => $cats[0]['id'], 'title' => 'مشکل در ورود به اتاق', 'body' => 'سلام، امکان ورود ندارم.'], $tok);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/tickets', [], $tok)['items']);
        $this->ok(200, 'GET', "/api/v1/tickets/{$t['id']}", [], $tok);
        $this->ok(200, 'POST', "/api/v1/tickets/{$t['id']}/cancel", [], $tok);

        $t2 = $this->ok(201, 'POST', '/api/v1/tickets', ['category_id' => $cats[0]['id'], 'title' => 'سؤال درباره برداشت', 'body' => 'زمان واریز چقدر است؟'], $tok);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/admin/tickets', [], $owner)['items']);
        $this->ok(200, 'POST', "/api/v1/admin/tickets/{$t2['id']}/close", [], $owner);

        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/owner/ticket-categories', [], $owner)['items']);
        $c = $this->ok(201, 'POST', '/api/v1/owner/ticket-categories', ['code' => 'payments', 'name' => 'پرداخت‌ها'], $owner);
        $this->ok(200, 'PATCH', "/api/v1/owner/ticket-categories/{$c['id']}", ['active' => false], $owner);
    }

    public function testUploadEndpointAndFileStream(): void
    {
        $u = $this->createUser();
        $tok = $this->userToken($u);
        $img = imagecreatetruecolor(16, 16);
        $path = tempnam(sys_get_temp_dir(), 'kzup');
        imagepng($img, $path);
        imagedestroy($img);
        $r = $this->call('POST', '/api/v1/uploads', ['purpose' => 'receipt'], $tok, ['content-type' => 'multipart/form-data'], [], ['file' => ['name' => 'receipt.png', 'type' => 'image/png', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)]]);
        @unlink($path);
        $this->assertStatus(201, $r);
        $id = $this->json($r)['data']['id'];
        $f = $this->call('GET', "/api/v1/files/$id", [], $tok);
        $this->assertStatus(200, $f);
    }

    public function testAppUpdateEndpoints(): void
    {
        [, $owner] = $this->createOwner();
        $rel = $this->ok(201, 'POST', '/api/v1/admin/app-releases', ['version_name' => '1.1.0', 'build_number' => 2, 'is_mandatory' => true, 'release_notes' => 'نسخهٔ تازه', 'download_url' => 'https://dl.example.com/killzone-1.1.0.apk', 'file_size' => 41231872], $owner);
        $this->assertNotEmpty($this->ok(200, 'GET', '/api/v1/admin/app-releases', [], $owner)['items']);
        $this->ok(200, 'PATCH', "/api/v1/admin/app-releases/{$rel['id']}", ['title' => 'فصل جدید'], $owner);
        $d = $this->ok(200, 'GET', '/api/v1/app/update?platform=android&build=1');
        $this->assertTrue($d['update_available']);
        $this->assertTrue($d['mandatory']);
        $this->ok(200, 'DELETE', "/api/v1/admin/app-releases/{$rel['id']}", [], $owner);
    }
}
