<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use Tests\Factory;
use Tests\TestCase;

final class SettlementConcurrencyTest extends TestCase
{
    use Factory;
    use ConcurrencyHelper;

    public function testParallelFinalizeSettlesExactlyOnce(): void
    {
        $room = $this->makeRoom(['team_format' => 'solo', 'player_capacity' => 4, 'entry_fee' => 10000, 'payout_model' => 'team_placement',
            'payout_config' => ['placements' => [['place' => 1, 'bps' => 10000]]]]);
        $svc = $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class);
        $users = [];
        for ($i = 1; $i <= 4; $i++) {
            $u = $this->createUser();
            $this->fund($u, 10000);
            $svc->registerSolo((int) $u['id'], $room['id'], $i, 1);
            $users[] = $u;
        }
        $ctx = $this->staffContext();
        $rs = $this->app->get(\App\Modules\Rooms\RoomService::class);
        $rs->start($room['id'], 'owner', $ctx->id);
        $rs->complete($ctx, $room['id']);
        $results = $this->app->get(\App\Modules\Results\ResultService::class);
        $results->saveDraft($ctx, $room['id'], ['placements' => [['place' => 1, 'slot_number' => 2]]]);
        $results->publish($ctx, $room['id']);
        $hash = $this->app->get(\App\Modules\Results\SettlementService::class)->preview($room['id'])['preview_hash'];

        $jobs = [];
        for ($i = 0; $i < 5; $i++) {
            $jobs[] = ['settle', ['admin_id' => $ctx->id, 'room' => $room['id'], 'preview_hash' => $hash, 'key' => 'k' . $i]];
        }
        $out = $this->parallel($jobs);
        $this->assertCount(1, array_filter($out, fn ($r) => $r['ok']), json_encode($out));
        $this->assertSame(36000, $this->available($users[1]));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM settlements'));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM journals WHERE type = 'prize'"));
        $this->assertLedgerConsistent();
    }
}
