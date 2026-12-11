<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Factory;
use Tests\TestCase;

final class AvatarFramesTest extends TestCase
{
    use Factory;

    // Seeded tiers: جام چوبی [0,100) برنز [100,400) نقره [400,800) طلا [800,1400) افسانه [1400,∞)

    private function frames(string $token): array
    {
        $r = $this->call('GET', '/api/v1/me/frames', [], $token);
        $this->assertStatus(200, $r);
        return $this->json($r)['data'];
    }

    private function unlocked(array $data): array
    {
        return array_values(array_map(fn ($i) => $i['key'], array_filter($data['items'], fn ($i) => $i['unlocked'])));
    }

    public function testFramesUnlockByRank(): void
    {
        $cases = [
            [50, 'جام چوبی', []],
            [100, 'برنز', ['bronze']],
            [500, 'نقره', ['bronze', 'silver']],
            [900, 'طلا', ['bronze', 'silver', 'gold_crown', 'gold_blaze']],
            [2000, 'افسانه', ['bronze', 'silver', 'gold_crown', 'gold_blaze', 'legend_inferno', 'legend_aurora']],
        ];
        foreach ($cases as [$score, $tier, $keys]) {
            $t = $this->userToken($this->createUser(['score' => $score]));
            $d = $this->frames($t);
            $this->assertSame($tier, $d['tier']['name'], "score $score");
            $this->assertSame($keys, $this->unlocked($d), "score $score");
            $this->assertSame(count($keys), $d['unlocked_count']);
            $this->assertSame('auto', $d['choice']);
            // Automatic: the newest frame the rank unlocks; Wooden gets none.
            $this->assertSame($keys ? end($keys) : null, $d['current'], "score $score");
        }
        $gold = $this->frames($this->userToken($this->createUser(['score' => 900])));
        $blaze = array_values(array_filter($gold['items'], fn ($i) => $i['key'] === 'gold_blaze'))[0];
        $this->assertTrue($blaze['animated']);
        $inferno = array_values(array_filter($gold['items'], fn ($i) => $i['key'] === 'legend_inferno'))[0];
        $this->assertFalse($inferno['unlocked']);
        $this->assertSame(5, $inferno['unlock_tier']['order']);
        $this->assertSame('افسانه', $inferno['unlock_tier']['name']);
    }

    public function testChoosingAFrame(): void
    {
        $u = $this->createUser(['score' => 900]);
        $t = $this->userToken($u);
        $r = $this->call('PUT', '/api/v1/me/frame', ['frame' => 'silver'], $t);
        $this->assertStatus(200, $r);
        $this->assertSame('silver', $this->json($r)['data']['current']);
        $this->assertSame('silver', $this->json($r)['data']['choice']);

        // Locked, unknown and missing frames are refused.
        $locked = $this->call('PUT', '/api/v1/me/frame', ['frame' => 'legend_aurora'], $t);
        $this->assertStatus(422, $locked);
        $this->assertSame('frame_locked', $this->json($locked)['error']['code'] ?? $this->json($locked)['code'] ?? null);
        $this->assertStatus(422, $this->call('PUT', '/api/v1/me/frame', ['frame' => 'nope'], $t));
        $this->assertStatus(422, $this->call('PUT', '/api/v1/me/frame', [], $t));
        $this->assertSame('silver', $this->frames($t)['current']);

        // No frame, then back to automatic.
        $none = $this->json($this->call('PUT', '/api/v1/me/frame', ['frame' => 'none'], $t))['data'];
        $this->assertNull($none['current']);
        $this->assertSame('none', $none['choice']);
        $auto = $this->json($this->call('PUT', '/api/v1/me/frame', ['frame' => 'auto'], $t))['data'];
        $this->assertSame('gold_blaze', $auto['current']);
        $this->assertSame('auto', $auto['choice']);

        $me = $this->json($this->call('GET', '/api/v1/me', [], $t))['data'];
        $this->assertSame('gold_blaze', $me['avatar_frame']);
    }

    public function testFrameFollowsTheRankDown(): void
    {
        $u = $this->createUser(['score' => 900]);
        $t = $this->userToken($u);
        $this->assertStatus(200, $this->call('PUT', '/api/v1/me/frame', ['frame' => 'gold_crown'], $t));
        // Falls to Silver: the Gold frame is hidden, the automatic pick shows instead.
        $this->db->run('UPDATE users SET score = 450 WHERE id = ?', [$u['id']]);
        $d = $this->frames($t);
        $this->assertSame('gold_crown', $d['choice']);
        $this->assertSame('silver', $d['current']);
        // Back to Gold: the chosen frame returns.
        $this->db->run('UPDATE users SET score = 850 WHERE id = ?', [$u['id']]);
        $this->assertSame('gold_crown', $this->frames($t)['current']);
        // Wooden: nothing.
        $this->db->run('UPDATE users SET score = 10 WHERE id = ?', [$u['id']]);
        $this->assertNull($this->frames($t)['current']);
    }

    public function testOtherPlayersSeeTheFrame(): void
    {
        $gold = $this->createUser(['score' => 900]);
        $gt = $this->userToken($gold);
        $this->assertStatus(200, $this->call('PUT', '/api/v1/me/frame', ['frame' => 'gold_crown'], $gt));
        $viewer = $this->userToken($this->createUser(['score' => 0]));

        $profile = $this->json($this->call('GET', "/api/v1/users/{$gold['public_id']}/profile", [], $viewer))['data'];
        $this->assertSame('gold_crown', $profile['avatar_frame']);

        $tier = $this->db->value('SELECT id FROM rank_tiers WHERE name = ?', ['طلا']);
        $lb = $this->json($this->call('GET', "/api/v1/rankings/tiers/$tier/leaderboard", [], $viewer));
        $row = array_values(array_filter($lb['data']['items'] ?? [], fn ($i) => $i['id'] === $gold['public_id']));
        $this->assertNotEmpty($row);
        $this->assertSame('gold_crown', $row[0]['avatar_frame']);

        $team = $this->json($this->call('POST', '/api/v1/teams', ['name' => 'Frames', 'size' => 2], $gt))['data'];
        $seen = $this->json($this->call('GET', "/api/v1/teams/{$team['id']}", [], $viewer))['data'];
        $this->assertSame('gold_crown', $seen['leader']['avatar_frame']);
        $this->assertSame('gold_crown', $seen['members'][0]['avatar_frame']);

        $home = $this->json($this->call('GET', '/api/v1/home', [], $gt))['data'];
        $this->assertSame('gold_crown', $home['profile']['avatar_frame']);
    }

    public function testCatalogIsOwnerConfigurable(): void
    {
        $info = $this->json($this->call('GET', '/api/v1/system/info'))['data'];
        $this->assertCount(6, $info['avatar_frames']);
        $this->assertSame(['key' => 'bronze', 'name' => 'قاب برنزی', 'animated' => false, 'unlock_tier' => 2], $info['avatar_frames'][0]);

        [, $owner] = $this->createOwner();
        $bad = [['key' => 'none', 'name' => 'x', 'animated' => false, 'unlock_tier' => 1]];
        $this->assertStatus(422, $this->call('PUT', '/api/v1/owner/settings/avatars', ['values' => ['frames' => $bad], 'confirm_password' => 'OwnerPass12345'], $owner));
        $this->assertStatus(422, $this->call('PUT', '/api/v1/owner/settings/avatars', ['values' => ['frames' => [['key' => 'a1', 'name' => 'x', 'animated' => false, 'unlock_tier' => 0]]], 'confirm_password' => 'OwnerPass12345'], $owner));
        $ok = [['key' => 'starter', 'name' => 'آغاز', 'animated' => false, 'unlock_tier' => 1]];
        $this->assertStatus(200, $this->call('PUT', '/api/v1/owner/settings/avatars', ['values' => ['frames' => $ok], 'confirm_password' => 'OwnerPass12345'], $owner));
        $t = $this->userToken($this->createUser(['score' => 0]));
        $d = $this->frames($t);
        $this->assertSame(['starter'], $this->unlocked($d));
        $this->assertSame('starter', $d['current']);
    }
}
