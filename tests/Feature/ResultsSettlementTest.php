<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Factory;
use Tests\TestCase;

final class ResultsSettlementTest extends TestCase
{
    use Factory;

    /** Creates a paid duo room with $teams full teams registered solo into slots 1..n, then starts & completes it. */
    private function playedRoom(array $roomCfg, int $teams, int $fee = 10000): array
    {
        $room = $this->makeRoom(array_merge(['team_format' => 'duo', 'player_capacity' => 8, 'entry_fee' => $fee], $roomCfg));
        $svc = $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class);
        $players = [];
        for ($s = 1; $s <= $teams; $s++) {
            for ($seat = 1; $seat <= 2; $seat++) {
                $u = $this->createUser();
                $this->fund($u, $fee);
                $svc->registerSolo((int) $u['id'], $room['id'], $s, $seat);
                $players[$s][] = $u;
            }
        }
        $ctx = $this->staffContext();
        $rs = $this->app->get(\App\Modules\Rooms\RoomService::class);
        $rs->start($room['id'], 'owner', $ctx->id);
        $rs->complete($ctx, $room['id']);
        return [$room, $players];
    }

    private function admin(): string
    {
        return $this->createAdmin(['results.enter', 'results.publish', 'results.correct', 'settlements.finalize', 'rooms.view'])[1];
    }

    public function testTeamPayoutFullFlowReconcilesAndPreventsDuplicateSettlement(): void
    {
        $cfg = ['payout_model' => 'team_placement', 'payout_config' => ['placements' => [['place' => 1, 'bps' => 6000], ['place' => 2, 'bps' => 3000], ['place' => 3, 'bps' => 1000]]]];
        [$room, $players] = $this->playedRoom($cfg, 4);
        $tok = $this->admin();
        $payload = ['placements' => [['place' => 1, 'slot_number' => 3], ['place' => 2, 'slot_number' => 1], ['place' => 3, 'slot_number' => 2]]];
        $this->assertStatus(200, $this->call('PUT', '/api/v1/admin/rooms/' . $room['id'] . '/results', ['payload' => $payload], $tok));
        // preview before publish not allowed
        $this->assertStatus(422, $this->call('GET', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/preview', [], $tok));
        $this->assertStatus(422, $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/results/publish', ['confirm' => false], $tok));
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/results/publish', ['confirm' => true], $tok));
        // draft edits are no longer possible
        $this->assertStatus(409, $this->call('PUT', '/api/v1/admin/rooms/' . $room['id'] . '/results', ['payload' => $payload], $tok));

        $preview = $this->json($this->call('GET', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/preview', [], $tok))['data'];
        $this->assertSame(72000, $preview['budget']);
        $this->assertSame(72000, $preview['total_distributed'] + $preview['remainder']);
        $this->assertSame(0, $this->available($players[3][0]), 'nothing paid on preview');

        $fin = $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/finalize', ['preview_hash' => $preview['preview_hash'], 'confirm' => true], $tok, $this->idem());
        $this->assertStatus(200, $fin);
        $this->assertSame(21600, $this->available($players[3][0]));   // 60% of 72000 / 2
        $this->assertSame(10800, $this->available($players[1][1]));   // 30% / 2
        $this->assertSame(3600, $this->available($players[2][0]));    // 10% / 2
        $this->assertSame(0, $this->available($players[4][0]));
        $ledger = $this->app->get(\App\Modules\Wallet\LedgerService::class);
        $this->assertSame(0, $ledger->accountBalance('room_pool', (int) $this->roomRow($room['id'])['id']));
        // duplicate settlement with a new key is rejected; no double payment
        $dup = $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/finalize', ['preview_hash' => $preview['preview_hash'], 'confirm' => true], $tok, $this->idem());
        $this->assertStatus(409, $dup);
        $this->assertPersian($this->json($dup)['message']);
        $this->assertSame(21600, $this->available($players[3][0]));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM settlements"));
        $this->assertGreaterThan(0, (int) $this->db->value("SELECT COUNT(*) FROM notifications WHERE type = 'prize_paid'"));
        $this->assertLedgerConsistent();
        return;
    }

    public function testCorrectionReversesSettlementAndRequiresPermissionAndReason(): void
    {
        $cfg = ['payout_model' => 'team_placement', 'payout_config' => ['placements' => [['place' => 1, 'bps' => 10000]]]];
        [$room, $players] = $this->playedRoom($cfg, 2);
        $tok = $this->admin();
        $this->call('PUT', '/api/v1/admin/rooms/' . $room['id'] . '/results', ['payload' => ['placements' => [['place' => 1, 'slot_number' => 1]]]], $tok);
        $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/results/publish', ['confirm' => true], $tok);
        $hash = $this->json($this->call('GET', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/preview', [], $tok))['data']['preview_hash'];
        $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/finalize', ['preview_hash' => $hash, 'confirm' => true], $tok, $this->idem());
        $this->assertSame(18000, $this->available($players[1][0]));
        $entriesBefore = (int) $this->db->value('SELECT COUNT(*) FROM ledger_entries');

        [, $noCorrect] = $this->createAdmin(['results.enter', 'results.publish']);
        $body = ['payload' => ['placements' => [['place' => 1, 'slot_number' => 2]]], 'reason' => 'wrong winner recorded', 'confirm' => true];
        $this->assertStatus(403, $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/results/correct', $body, $noCorrect, $this->idem()));
        $this->assertStatus(422, $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/results/correct', array_merge($body, ['reason' => '']), $tok, $this->idem()));
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/results/correct', $body, $tok, $this->idem()));
        // reversal journal posted, old rows untouched
        $this->assertSame(0, $this->available($players[1][0]));
        $this->assertGreaterThan($entriesBefore, (int) $this->db->value('SELECT COUNT(*) FROM ledger_entries'));
        $this->assertSame('reversed', $this->db->value('SELECT status FROM settlements LIMIT 1'));
        // re-settle on the corrected version
        $p2 = $this->json($this->call('GET', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/preview', [], $tok))['data'];
        $this->assertSame(2, $p2['result_version']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/finalize', ['preview_hash' => $p2['preview_hash'], 'confirm' => true], $tok, $this->idem()));
        $this->assertSame(18000, $this->available($players[2][1]));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action = 'results.corrected'"));
        $hist = $this->json($this->call('GET', '/api/v1/admin/rooms/' . $room['id'] . '/results/history', [], $tok))['data']['items'];
        $this->assertSame('wrong winner recorded', end($hist)['reason']);
        $this->assertLedgerConsistent();
    }

    public function testPreviewMismatchBlocksFinalize(): void
    {
        $cfg = ['payout_model' => 'team_placement', 'payout_config' => ['placements' => [['place' => 1, 'bps' => 10000]]]];
        [$room] = $this->playedRoom($cfg, 2);
        $tok = $this->admin();
        $this->call('PUT', '/api/v1/admin/rooms/' . $room['id'] . '/results', ['payload' => ['placements' => [['place' => 1, 'slot_number' => 1]]]], $tok);
        $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/results/publish', ['confirm' => true], $tok);
        $r = $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/finalize', ['preview_hash' => str_repeat('a', 64), 'confirm' => true], $tok, $this->idem());
        $this->assertStatus(409, $r);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM settlements'));
    }

    public function testIndividualPayoutForSmallRoom(): void
    {
        [$room, $players] = $this->playedRoom(['payout_model' => 'individual'], 3);
        $tok = $this->admin();
        $p = fn ($u) => $u['public_id'];
        $payload = ['players' => [
            ['user_id' => $p($players[1][0]), 'prize' => 20000, 'score_delta' => 30],
            ['user_id' => $p($players[1][1]), 'prize' => 0, 'score_delta' => -5],
            ['user_id' => $p($players[2][0]), 'prize' => 15000, 'score_delta' => 10],
        ]];
        $this->assertStatus(200, $this->call('PUT', '/api/v1/admin/rooms/' . $room['id'] . '/results', ['payload' => $payload], $tok));
        $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/results/publish', ['confirm' => true], $tok);
        $pv = $this->json($this->call('GET', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/preview', [], $tok))['data'];
        $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/finalize', ['preview_hash' => $pv['preview_hash'], 'confirm' => true], $tok, $this->idem());
        $this->assertSame(20000, $this->available($players[1][0]));
        $this->assertSame(0, $this->available($players[1][1]), 'teammate values are independent');
        $this->assertSame(15000, $this->available($players[2][0]));
        // remainder 54000-35000 = 19000 -> platform revenue (default policy)
        $this->assertSame(19000, (int) $this->db->value("SELECT COALESCE(SUM(amount),0) FROM ledger_entries WHERE entry_type = 'settlement_remainder'"));
        $this->assertLedgerConsistent();
    }

    public function testIndividualModeRejectedForMoreThanThreeTeams(): void
    {
        [$room, $players] = $this->playedRoom(['payout_model' => 'individual'], 4);
        $r = $this->call('PUT', '/api/v1/admin/rooms/' . $room['id'] . '/results', ['payload' => ['players' => [['user_id' => $players[1][0]['public_id'], 'prize' => 1]]]], $this->admin());
        $this->assertStatus(422, $r);
        $this->assertPersian($this->json($r)['message']);
    }

    public function testKillBasedSettlementWithAbsenceAndNoAssists(): void
    {
        $cfg = ['team_format' => 'squad', 'player_capacity' => 8, 'payout_model' => 'kill_based', 'payout_config' => ['method' => 'per_kill', 'per_kill_amount' => 1000, 'budget' => 30000]];
        $room = $this->makeRoom(array_merge(['entry_fee' => 5000], $cfg));
        $svc = $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class);
        $users = [];
        for ($i = 0; $i < 6; $i++) {
            $u = $this->createUser();
            $this->fund($u, 5000);
            $svc->registerSolo((int) $u['id'], $room['id'], null, null);
            $users[] = $u;
        }
        $ctx = $this->staffContext();
        $this->app->get(\App\Modules\Rooms\RoomService::class)->start($room['id'], 'owner', $ctx->id);
        $tok = $this->admin();
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/absences', ['user_ids' => [$users[5]['public_id']], 'absent' => true], $tok));
        $this->app->get(\App\Modules\Rooms\RoomService::class)->complete($ctx, $room['id']);
        $withAssist = ['players' => [['user_id' => $users[0]['public_id'], 'kills' => 3, 'assists' => 2]]];
        $r = $this->call('PUT', '/api/v1/admin/rooms/' . $room['id'] . '/results', ['payload' => $withAssist], $tok);
        $this->assertStatus(422, $r);
        $this->assertSame('assists_not_supported', $this->json($r)['code']);
        $payload = ['players' => [
            ['user_id' => $users[0]['public_id'], 'kills' => 12],
            ['user_id' => $users[1]['public_id'], 'kills' => 5],
            ['user_id' => $users[5]['public_id'], 'kills' => 9],
        ]];
        $this->call('PUT', '/api/v1/admin/rooms/' . $room['id'] . '/results', ['payload' => $payload], $tok);
        $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/results/publish', ['confirm' => true], $tok);
        $pv = $this->json($this->call('GET', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/preview', [], $tok))['data'];
        $this->assertSame(17000, $pv['total_distributed']);
        $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/finalize', ['preview_hash' => $pv['preview_hash'], 'confirm' => true], $tok, $this->idem());
        $this->assertSame(12000, $this->available($users[0]));
        $this->assertSame(5000, $this->available($users[1]));
        $this->assertSame(0, $this->available($users[5]), 'absent player not eligible');
        $this->assertSame(2, (int) $this->db->value("SELECT COUNT(*) FROM ledger_entries WHERE entry_type = 'kill_reward'"));
        // public results visible to players
        $pub = $this->call('GET', '/api/v1/rooms/' . $room['id'] . '/results', [], $this->userToken($users[2]));
        $this->assertStatus(200, $pub);
        $this->assertLedgerConsistent();
    }

    public function testKillBudgetExceededBlocksSettlement(): void
    {
        $cfg = ['payout_model' => 'kill_based', 'payout_config' => ['method' => 'per_kill', 'per_kill_amount' => 5000, 'budget' => 100000]];
        [$room, $players] = $this->playedRoom($cfg, 2);
        $tok = $this->admin();
        $this->call('PUT', '/api/v1/admin/rooms/' . $room['id'] . '/results', ['payload' => ['players' => [['user_id' => $players[1][0]['public_id'], 'kills' => 20]]]], $tok);
        $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/results/publish', ['confirm' => true], $tok);
        $r = $this->call('GET', '/api/v1/admin/rooms/' . $room['id'] . '/settlement/preview', [], $tok);
        $this->assertStatus(422, $r);
        $this->assertSame('budget_exceeded', $this->json($r)['code']);
        $this->assertPersian($this->json($r)['message']);
    }
}
