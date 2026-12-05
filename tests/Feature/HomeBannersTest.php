<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Factory;
use Tests\TestCase;

final class HomeBannersTest extends TestCase
{
    use Factory;

    public function testBannerActionValidationPreventsOpenRedirects(): void
    {
        [, $mgr] = $this->createAdmin(['banners.manage']);
        $bad = [
            ['action_type' => 'external_url', 'action_value' => 'javascript:alert(1)'],
            ['action_type' => 'external_url', 'action_value' => 'http://example.com'],
            ['action_type' => 'external_url', 'action_value' => '//evil.com'],
            ['action_type' => 'external_url', 'action_value' => 'https://user:pass@evil.com'],
            ['action_type' => 'internal_screen', 'action_value' => 'admin_panel'],
            ['action_type' => 'room', 'action_value' => '00000000-0000-4000-8000-000000000000'],
        ];
        foreach ($bad as $b) {
            $r = $this->call('POST', '/api/v1/admin/banners', ['title' => 'Promo'] + $b, $mgr);
            $this->assertStatus(422, $r);
        }
        $this->setting('banners', ['allowed_external_hosts' => ['instagram.com']]);
        $this->assertStatus(422, $this->call('POST', '/api/v1/admin/banners', ['title' => 'P', 'action_type' => 'external_url', 'action_value' => 'https://evil.com/x'], $mgr));
        $this->assertStatus(201, $this->call('POST', '/api/v1/admin/banners', ['title' => 'IG', 'action_type' => 'external_url', 'action_value' => 'https://www.instagram.com/killzone'], $mgr));
        $room = $this->makeRoom();
        $this->assertStatus(201, $this->call('POST', '/api/v1/admin/banners', ['title' => 'Room', 'action_type' => 'room', 'action_value' => $room['id'], 'sort_order' => 1], $mgr));
        $this->assertStatus(422, $this->call('POST', '/api/v1/admin/banners', ['title' => 'T', 'action_type' => 'tournament', 'action_value' => $room['id']], $mgr));
        $list = $this->json($this->call('GET', '/api/v1/banners', [], $this->userToken($this->createUser())))['data']['items'];
        $this->assertCount(2, $list);
    }

    public function testHomeDashboardIsSafeAndGrouped(): void
    {
        $u = $this->createUser(['score' => 150]);
        $depositor = $this->createUser(['display_name' => 'Mohammad']);
        $d = $this->app->get(\App\Modules\Deposits\DepositService::class)->create((int) $depositor['id'], ['amount' => 50000, 'transfer_reference' => 'HOME-1', 'receipt_file_id' => $this->receipt($depositor)]);
        $this->app->get(\App\Modules\Deposits\DepositService::class)->approve($this->staffContext(), $d['id']);
        $this->app->get(\App\Modules\Deposits\DepositService::class)->create((int) $depositor['id'], ['amount' => 70000, 'transfer_reference' => 'HOME-2', 'receipt_file_id' => $this->receipt($depositor)]);
        $br = $this->makeRoom(['game_type' => 'battle_royale', 'team_format' => 'squad', 'player_capacity' => 40]);
        $mp = $this->makeRoom(['game_type' => 'multiplayer', 'team_format' => 'duo', 'player_capacity' => 10]);
        $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class)->registerSolo((int) $u['id'], $mp['id'], null, null);
        $h = $this->json($this->call('GET', '/api/v1/home', [], $this->userToken($u)))['data'];
        $this->assertSame('برنز', $h['profile']['rank']['name']);
        $this->assertSame($br['id'], $h['available_rooms']['battle_royale']['squad'][0]['id']);
        $this->assertSame($mp['id'], $h['my_active_rooms'][0]['id']);
        $this->assertCount(1, $h['latest_deposits'], 'only approved deposits');
        $this->assertSame(['display_name', 'amount', 'approved_at'], array_keys($h['latest_deposits'][0]));
        $this->assertSame('Mo****', $h['latest_deposits'][0]['display_name']);
        $json = json_encode($h);
        $this->assertStringNotContainsString('HOME-1', $json, 'no bank reference leaked');
        $this->assertStringNotContainsString($depositor['email'], $json);
        $this->assertArrayHasKey('unread_count', $h['notifications']);
    }

    public function testOwnerDashboardOwnerOnly(): void
    {
        [, $owner] = $this->createOwner();
        [, $admin] = $this->createAdmin(['finance.reports']);
        $this->createUser();
        $this->assertStatus(403, $this->call('GET', '/api/v1/owner/dashboard', [], $admin));
        $d = $this->json($this->call('GET', '/api/v1/owner/dashboard', [], $owner))['data'];
        $this->assertSame(1, $d['users']['total']);
        $this->assertArrayHasKey('platform_revenue', $d);
        $this->assertArrayHasKey('security', $d);
    }
}
