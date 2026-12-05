<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\ApiException;
use App\Modules\Results\SettlementCalculator;
use PHPUnit\Framework\TestCase;

final class SettlementCalculatorTest extends TestCase
{
    /** 4 duo teams (slots 1..4), fee 10,000 each, user ids 1..8 */
    private function duoParticipants(array $absent = []): array
    {
        $p = [];
        for ($u = 1; $u <= 8; $u++) {
            $p[$u] = ['user_id' => $u, 'slot_number' => intdiv($u - 1, 2) + 1, 'absent' => in_array($u, $absent, true), 'fee' => 10000];
        }
        return $p;
    }

    private function teamCfg(array $o = []): array
    {
        return array_merge([
            'placements' => [['place' => 1, 'bps' => 5000], ['place' => 2, 'bps' => 3000], ['place' => 3, 'bps' => 2000]],
            'member_split' => 'equal', 'loser_refund_bps' => 0, 'include_absent_in_loser_refund' => false,
            'include_absent_in_prize' => false, 'awards' => [], 'remainder_policy' => 'platform', 'sponsor_amount' => 0,
        ], $o);
    }

    private function teamResult(array $placements = [[1, 2], [2, 1], [3, 4]], array $awards = []): array
    {
        return ['mode' => 'team', 'placements' => array_map(fn ($x) => ['place' => $x[0], 'slot_number' => $x[1]], $placements), 'team_members_custom' => [], 'awards' => $awards, 'team_score_deltas' => [], 'players' => [], 'winners' => []];
    }

    public function testTeamPlacementReconcilesExactly(): void
    {
        // pool = 8 * 9,000 = 72,000 (fee net of 10% platform fee)
        $c = SettlementCalculator::compute(['payout_model' => 'team_placement'], $this->teamCfg(), $this->duoParticipants(), $this->teamResult(), 72001);
        $this->assertSame(72001, $c['budget']);
        $byUser = [];
        foreach ($c['lines'] as $l) {
            $byUser[$l['user_id']] = ($byUser[$l['user_id']] ?? 0) + $l['amount'];
        }
        // 1st (slot 2 => users 3,4): floor(72001*0.5)=36000 -> 18000 each
        $this->assertSame(18000, $byUser[3]);
        $this->assertSame(18000, $byUser[4]);
        // 2nd (slot 1): floor(72001*0.3)=21600 -> 10800 each
        $this->assertSame(10800, $byUser[1]);
        // 3rd (slot 4): floor(72001*0.2)=14400 -> 7200 each
        $this->assertSame(7200, $byUser[7]);
        $this->assertArrayNotHasKey(5, $byUser);
        $this->assertSame($c['budget'], $c['total'] + $c['remainder'], 'nothing lost or created');
        $this->assertSame(1, $c['remainder']);
    }

    public function testLoserRefundExcludesAbsentAndAwardsUnassignedReturnToPool(): void
    {
        $cfg = $this->teamCfg([
            'loser_refund_bps' => 2000,
            'placements' => [['place' => 1, 'bps' => 6000], ['place' => 2, 'bps' => 2000]],
            'awards' => [['code' => 'mvp', 'name' => 'MVP', 'bps' => 1000], ['code' => 'clutch', 'name' => 'Clutch', 'amount' => 500]],
        ]);
        $c = SettlementCalculator::compute(['payout_model' => 'team_placement'], $cfg, $this->duoParticipants([6]), $this->teamResult([[1, 1], [2, 2]], [['code' => 'mvp', 'user_id' => 1]]), 72000);
        $refunds = array_values(array_filter($c['lines'], fn ($l) => $l['kind'] === 'loser_refund'));
        // losers: slots 3,4 => users 5,6,7,8; user 6 absent -> excluded
        $this->assertSame([5, 7, 8], array_column($refunds, 'user_id'));
        $this->assertSame([2000, 2000, 2000], array_column($refunds, 'amount'));
        $base = 72000 - 6000;
        $mvp = array_values(array_filter($c['lines'], fn ($l) => $l['kind'] === 'award'));
        $this->assertSame(intdiv($base * 1000, 10000), $mvp[0]['amount']);
        $this->assertSame(500, $c['unallocated'], 'unassigned clutch award returns to the pool');
        $this->assertSame($c['budget'], $c['total'] + $c['remainder']);
    }

    public function testAbsentWinnerExcludedFromEqualSplit(): void
    {
        $c = SettlementCalculator::compute(['payout_model' => 'team_placement'], $this->teamCfg(), $this->duoParticipants([3]), $this->teamResult(), 72000);
        $u4 = array_sum(array_column(array_filter($c['lines'], fn ($l) => $l['user_id'] === 4), 'amount'));
        $this->assertSame(36000, $u4);
        $this->assertEmpty(array_filter($c['lines'], fn ($l) => $l['user_id'] === 3));
    }

    public function testIndividualPrizesWithinBudgetAndZeroAllowed(): void
    {
        $result = ['mode' => 'individual', 'placements' => [], 'awards' => [], 'team_members_custom' => [], 'team_score_deltas' => [], 'winners' => [],
            'players' => [['user_id' => 1, 'prize' => 30000], ['user_id' => 2, 'prize' => 0], ['user_id' => 3, 'prize' => 12000]]];
        $c = SettlementCalculator::compute(['payout_model' => 'individual'], ['remainder_policy' => 'platform', 'sponsor_amount' => 0], $this->duoParticipants(), $result, 50000);
        $this->assertSame(42000, $c['total']);
        $this->assertCount(2, $c['lines']);
        $result['players'][0]['prize'] = 40000;
        $this->expectException(ApiException::class);
        SettlementCalculator::compute(['payout_model' => 'individual'], ['remainder_policy' => 'platform', 'sponsor_amount' => 0], $this->duoParticipants(), $result, 50000);
    }

    private function killResult(array $kills, array $winners = []): array
    {
        return ['mode' => 'kill', 'placements' => [], 'awards' => [], 'team_members_custom' => [], 'team_score_deltas' => [], 'winners' => $winners,
            'players' => array_map(fn ($u, $k) => ['user_id' => $u, 'kills' => $k], array_keys($kills), $kills)];
    }

    public function testKillPerKillCalculationAbsentIneligible(): void
    {
        $cfg = ['method' => 'per_kill', 'per_kill_amount' => 1000, 'budget' => 50000, 'winner_selection' => 'none', 'rank_awards' => [], 'cap_rule' => 'block', 'remainder_policy' => 'platform', 'sponsor_amount' => 0];
        $c = SettlementCalculator::compute(['payout_model' => 'kill_based'], $cfg, $this->duoParticipants([2]), $this->killResult([1 => 7, 2 => 9, 3 => 0, 4 => 12]), 72000);
        $this->assertSame([1 => 7000, 4 => 12000], array_column($c['lines'], 'amount', 'user_id'));
        $this->assertSame(19000, $c['total']);
        foreach ($c['lines'] as $l) {
            $this->assertArrayNotHasKey('assists', $l['detail']);
        }
    }

    public function testKillBudgetCapBlocksOrScalesWhenConfigured(): void
    {
        $cfg = ['method' => 'per_kill', 'per_kill_amount' => 1000, 'budget' => 10000, 'winner_selection' => 'none', 'rank_awards' => [], 'cap_rule' => 'block', 'remainder_policy' => 'platform', 'sponsor_amount' => 0];
        try {
            SettlementCalculator::compute(['payout_model' => 'kill_based'], $cfg, $this->duoParticipants(), $this->killResult([1 => 8, 3 => 7]), 72000);
            $this->fail('overpay must block');
        } catch (ApiException $e) {
            $this->assertSame('budget_exceeded', $e->code());
        }
        $cfg['cap_rule'] = 'proportional';
        $c = SettlementCalculator::compute(['payout_model' => 'kill_based'], $cfg, $this->duoParticipants(), $this->killResult([1 => 8, 3 => 7]), 72000);
        $this->assertSame([1 => 5333, 3 => 4666], array_column($c['lines'], 'amount', 'user_id'));
        $this->assertSame(1, $c['rounding_remainder']);
        $this->assertLessThanOrEqual(10000, $c['total']);
    }

    public function testKillRankTopPlayersAndTopTeamsExplicitSplit(): void
    {
        $cfg = ['method' => 'rank', 'per_kill_amount' => 0, 'budget' => null, 'winner_selection' => 'top3_players',
            'rank_awards' => [['rank' => 1, 'bps' => 5000], ['rank' => 2, 'amount' => 10000], ['rank' => 3, 'bps' => 1000]], 'cap_rule' => 'block', 'remainder_policy' => 'platform', 'sponsor_amount' => 0];
        $c = SettlementCalculator::compute(['payout_model' => 'kill_based'], $cfg, $this->duoParticipants(), $this->killResult([], [['rank' => 1, 'user_id' => 5], ['rank' => 2, 'user_id' => 2]]), 60000);
        $this->assertSame([2 => 10000, 5 => 30000], array_column($c['lines'], 'amount', 'user_id'));
        $this->assertSame(6000, $c['unallocated'], 'missing 3rd-place winner returns to pool');

        $cfg['winner_selection'] = 'top3_teams';
        $cfg['team_award_split'] = 'equal';
        $c = SettlementCalculator::compute(['payout_model' => 'kill_based'], $cfg, $this->duoParticipants(), $this->killResult([], [['rank' => 1, 'slot_number' => 3, 'members' => null]]), 60000);
        $this->assertSame([5 => 15000, 6 => 15000], array_column($c['lines'], 'amount', 'user_id'));

        $cfg['team_award_split'] = null;
        $this->expectException(ApiException::class);
        SettlementCalculator::compute(['payout_model' => 'kill_based'], $cfg, $this->duoParticipants(), $this->killResult([], [['rank' => 1, 'slot_number' => 3, 'members' => null]]), 60000);
    }

    public function testCombinedRequiresCapAndRespectsIt(): void
    {
        $cfg = ['method' => 'combined', 'per_kill_amount' => 1000, 'budget' => 20000, 'combined_budget' => 30000, 'winner_selection' => 'top3_players',
            'rank_awards' => [['rank' => 1, 'amount' => 15000]], 'cap_rule' => 'block', 'remainder_policy' => 'platform', 'sponsor_amount' => 0];
        $c = SettlementCalculator::compute(['payout_model' => 'kill_based'], $cfg, $this->duoParticipants(), $this->killResult([1 => 10], [['rank' => 1, 'user_id' => 1]]), 72000);
        $this->assertSame(25000, $c['total']);
        $this->expectException(ApiException::class);
        SettlementCalculator::compute(['payout_model' => 'kill_based'], $cfg, $this->duoParticipants(), $this->killResult([1 => 20], [['rank' => 1, 'user_id' => 1]]), 72000);
    }
}
