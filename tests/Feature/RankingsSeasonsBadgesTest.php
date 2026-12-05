<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Clock;
use App\Core\ValidationException;
use App\Modules\Rankings\RankService;
use Tests\Factory;
use Tests\TestCase;

final class RankingsSeasonsBadgesTest extends TestCase
{
    use Factory;

    public function testRankBoundaryValidation(): void
    {
        $ok = RankService::validateTiers([
            ['name' => 'A', 'min_score' => 0, 'max_score' => 100],
            ['name' => 'B', 'min_score' => 100, 'max_score' => 400],
            ['name' => 'C', 'min_score' => 400],
        ]);
        $this->assertCount(3, $ok);
        $bad = [
            'gap' => [['name' => 'A', 'min_score' => 0, 'max_score' => 100], ['name' => 'B', 'min_score' => 150]],
            'overlap' => [['name' => 'A', 'min_score' => 0, 'max_score' => 100], ['name' => 'B', 'min_score' => 90]],
            'not zero' => [['name' => 'A', 'min_score' => 10]],
            'bounded last' => [['name' => 'A', 'min_score' => 0, 'max_score' => 100]],
            'inverted' => [['name' => 'A', 'min_score' => 0, 'max_score' => 0], ['name' => 'B', 'min_score' => 0]],
            'dup name' => [['name' => 'A', 'min_score' => 0, 'max_score' => 10], ['name' => 'A', 'min_score' => 10]],
        ];
        foreach ($bad as $label => $tiers) {
            try {
                RankService::validateTiers($tiers);
                $this->fail("expected failure: $label");
            } catch (ValidationException $e) {
                $this->assertPersian($e->errors['tiers'][0]);
            }
        }
    }

    public function testAutomaticRankAssignmentBoundariesAndRecalculation(): void
    {
        $svc = $this->app->get(RankService::class);
        // seeded example tiers: [0,100) [100,400) [400,800) [800,1400) [1400,inf)
        $this->assertSame('جام چوبی', $svc->tierFor(99)['name']);
        $this->assertSame('برنز', $svc->tierFor(100)['name'], 'lower bound inclusive');
        $this->assertSame('برنز', $svc->tierFor(399)['name'], 'upper bound exclusive');
        $this->assertSame('افسانه', $svc->tierFor(999999)['name']);
        $u = $this->createUser(['score' => 450]);
        $t = $this->userToken($u);
        $me = $this->json($this->call('GET', '/api/v1/rankings/me', [], $t))['data'];
        $this->assertSame('نقره', $me['tier']['name']);
        $this->assertSame(350, $me['points_to_next_tier']);
        // Owner changes the tiers: rank recalculated immediately
        [, $owner] = $this->createOwner();
        $r = $this->call('PUT', '/api/v1/owner/rank-tiers', ['tiers' => [['name' => 'Low', 'min_score' => 0, 'max_score' => 500, 'leaderboard_size' => 10], ['name' => 'High', 'min_score' => 500]]], $owner);
        $this->assertStatus(200, $r);
        $this->assertSame('Low', $this->json($this->call('GET', '/api/v1/rankings/me', [], $t))['data']['tier']['name']);
        [, $admin] = $this->createAdmin(['settings.manage']);
        $this->assertStatus(403, $this->call('PUT', '/api/v1/owner/rank-tiers', ['tiers' => [['name' => 'X', 'min_score' => 0]]], $admin));
    }

    public function testLeaderboardOrderingTieBreakAndPrivacy(): void
    {
        Clock::freeze(new \DateTimeImmutable('2026-03-01 10:00:00', new \DateTimeZone('UTC')));
        $early = $this->createUser(['score' => 500, 'score_achieved_at' => '2026-03-01 09:00:00']);
        $late = $this->createUser(['score' => 500, 'score_achieved_at' => '2026-03-01 09:30:00']);
        $top = $this->createUser(['score' => 700, 'score_achieved_at' => '2026-03-01 09:45:00']);
        $this->createUser(['score' => 900]); // other tier
        $hidden = $this->createUser(['score' => 450, 'privacy_json' => json_encode(['show_score' => false])]);
        $tier = (int) $this->db->value('SELECT id FROM rank_tiers WHERE min_score = 400');
        $lb = $this->json($this->call('GET', "/api/v1/rankings/tiers/$tier/leaderboard", [], $this->userToken($early)))['data'];
        $this->assertSame([$top['public_id'], $early['public_id'], $late['public_id'], $hidden['public_id']], array_column($lb['items'], 'id'));
        $this->assertNull($lb['items'][3]['score'], 'score hidden per privacy');
        foreach ($lb['items'] as $it) {
            $this->assertArrayNotHasKey('email', $it);
            $this->assertArrayNotHasKey('kills', $it);
        }
        $this->setting('rankings', []);
        $this->db->run('UPDATE rank_tiers SET leaderboard_size = 2 WHERE id = ?', [$tier]);
        $this->assertCount(2, $this->json($this->call('GET', "/api/v1/rankings/tiers/$tier/leaderboard", [], $this->userToken($early)))['data']['items']);
        $me = $this->json($this->call('GET', '/api/v1/rankings/me', [], $this->userToken($late)))['data'];
        $this->assertSame(3, $me['position_in_tier']);
    }

    public function testScoreChangesFromPublishedResultsAreImmutableHistory(): void
    {
        $room = $this->makeRoom(['team_format' => 'duo', 'player_capacity' => 8, 'payout_model' => 'none']);
        $svc = $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class);
        $users = [];
        foreach ([[1, 1], [1, 2], [2, 1], [2, 2]] as [$s, $seat]) {
            $u = $this->createUser(['score' => 10]);
            $svc->registerSolo((int) $u['id'], $room['id'], $s, $seat);
            $users[] = $u;
        }
        $ctx = $this->staffContext();
        $rs = $this->app->get(\App\Modules\Rooms\RoomService::class);
        $rs->start($room['id'], 'owner', $ctx->id);
        $rs->complete($ctx, $room['id']);
        $res = $this->app->get(\App\Modules\Results\ResultService::class);
        // team delta for slot 1; small room => independent per-player override allowed
        $res->saveDraft($ctx, $room['id'], ['team_score_deltas' => [['slot_number' => 1, 'score_delta' => 50], ['slot_number' => 2, 'score_delta' => -20]], 'players' => [['user_id' => $users[1]['public_id'], 'score_delta' => 5]]]);
        $res->publish($ctx, $room['id']);
        $score = fn ($u) => (int) $this->db->value('SELECT score FROM users WHERE id = ?', [$u['id']]);
        $this->assertSame(60, $score($users[0]));
        $this->assertSame(15, $score($users[1]), "a teammate's value does not determine another's");
        $this->assertSame(0, $score($users[2]), 'score floors at 0');
        $h = $this->db->one('SELECT * FROM score_history WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$users[0]['id']]);
        $this->assertSame(10, (int) $h['previous_score']);
        $this->assertSame(50, (int) $h['delta']);
        $this->assertSame(60, (int) $h['new_score']);
        $this->assertNotNull($h['season_id']);
        $this->assertSame((int) $ctx->id, (int) $h['admin_id']);
        // correction reverses old deltas and applies the new ones
        $res->correct($ctx, $room['id'], ['team_score_deltas' => [['slot_number' => 1, 'score_delta' => 30]]], 'typo in delta');
        $this->assertSame(40, $score($users[0]));
        $this->assertSame(40, $score($users[1]));
        $this->assertSame(10, $score($users[2]));
        $hist = $this->json($this->call('GET', '/api/v1/rankings/score-history', [], $this->userToken($users[0])))['data']['items'];
        $this->assertCount(3, $hist);
    }

    public function testSeasonRolloverHalvesScoresArchivesAndIsIdempotent(): void
    {
        $a = $this->createUser(['score' => 31]);
        $b = $this->createUser(['score' => 1301]);
        $c = $this->createUser(['score' => 0]);
        $d = $this->createUser(['score' => 1]);
        [, $owner] = $this->createOwner();
        $season = $this->json($this->call('GET', '/api/v1/seasons/current', [], $owner))['data'];
        $this->assertSame(1, $season['number']);
        $this->assertStatus(422, $this->call('POST', '/api/v1/owner/seasons/rollover', ['confirm' => false, 'season_id' => $season['id']], $owner, $this->idem()));
        $r = $this->call('POST', '/api/v1/owner/seasons/rollover', ['confirm' => true, 'season_id' => $season['id']], $owner, $this->idem());
        $this->assertStatus(200, $r);
        $score = fn ($u) => (int) $this->db->value('SELECT score FROM users WHERE id = ?', [$u['id']]);
        $this->assertSame(15, $score($a));
        $this->assertSame(650, $score($b));
        $this->assertSame(0, $score($c));
        $this->assertSame(0, $score($d));
        // archive preserved the old scores and ranks
        $arch = $this->db->one('SELECT * FROM season_archives WHERE user_id = ?', [$b['id']]);
        $this->assertSame(1301, (int) $arch['score']);
        $this->assertSame('طلا', $arch['rank_name']);
        $this->assertSame(1, (int) $arch['position_in_rank']);
        $hist = $this->db->one("SELECT * FROM score_history WHERE user_id = ? AND source = 'rollover'", [$b['id']]);
        $this->assertSame(1301, (int) $hist['previous_score']);
        $this->assertSame(650, (int) $hist['new_score']);
        $this->assertNotNull($hist['rollover_id']);
        // repeating the same rollover (same season id) is rejected
        $again = $this->call('POST', '/api/v1/owner/seasons/rollover', ['confirm' => true, 'season_id' => $season['id']], $owner, $this->idem());
        $this->assertStatus(409, $again);
        $this->assertSame(650, $score($b));
        $this->assertSame(2, $this->json($this->call('GET', '/api/v1/seasons/current', [], $owner))['data']['number']);
        $old = $this->json($this->call('GET', '/api/v1/seasons/' . $season['id'] . '/leaderboard', [], $owner))['data'];
        $this->assertSame(1301, $old['items'][0]['score']);
    }

    public function testCronRolloverOnlyWhenDue(): void
    {
        $this->createUser(['score' => 100]);
        $runner = $this->app->get(\App\Services\CronRunner::class);
        $this->assertFalse($runner->run(['seasons'])['seasons']['rolled_over']);
        Clock::freeze(Clock::now()->modify('+31 days'));
        $res = $runner->run(['seasons']);
        $this->assertTrue($res['seasons']['rolled_over']);
        $this->assertFalse($runner->run(['seasons'])['seasons']['rolled_over'], 'new season is not due yet');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM season_rollovers'));
    }

    public function testBadgesGrantRevokeHistoryAndPublicProfile(): void
    {
        [, $manager] = $this->createAdmin(['badges.manage', 'badges.grant', 'users.view']);
        $b = $this->json($this->call('POST', '/api/v1/admin/badges', ['name' => 'Headshot Cup', 'category' => 'skill', 'description' => 'جایزه دستی'], $manager))['data'];
        $u = $this->createUser(['score' => 120]);
        $g = $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/badges', ['badge_id' => $b['id'], 'reason' => 'great match'], $manager);
        $this->assertStatus(201, $g);
        $this->assertStatus(409, $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/badges', ['badge_id' => $b['id']], $manager));
        $viewer = $this->userToken($this->createUser());
        $p = $this->json($this->call('GET', '/api/v1/users/' . $u['public_id'] . '/profile', [], $viewer))['data'];
        $this->assertSame('Headshot Cup', $p['badges'][0]['name']);
        $this->assertSame('برنز', $p['rank']['name']);
        $this->assertSame(0, $p['matches']['completed_matches']);
        // privacy hides sections
        $this->call('PUT', '/api/v1/me/privacy', ['show_badges' => false, 'show_rank' => false], $this->userToken($u));
        $p = $this->json($this->call('GET', '/api/v1/users/' . $u['public_id'] . '/profile', [], $viewer))['data'];
        $this->assertArrayNotHasKey('badges', $p);
        $this->assertArrayNotHasKey('rank', $p);
        $ubid = $this->json($g)['data']['user_badge_id'];
        $this->assertStatus(200, $this->call('POST', "/api/v1/admin/user-badges/$ubid/revoke", ['reason' => 'mistake'], $manager));
        $hist = $this->json($this->call('GET', '/api/v1/admin/users/' . $u['public_id'] . '/badges', [], $manager))['data']['items'];
        $this->assertSame('revoked', $hist[0]['status']);
        $this->assertSame('mistake', $hist[0]['revoke_reason']);
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM user_badges WHERE status = 'active'"));
        // kills never grant badges automatically (no rule exists): nothing else granted
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM user_badges'));
    }
}
