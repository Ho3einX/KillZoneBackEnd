<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use App\Core\Clock;
use Tests\Factory;
use Tests\TestCase;

final class SeasonConcurrencyTest extends TestCase
{
    use Factory;
    use ConcurrencyHelper;

    public function testConcurrentManualAndCronRolloverRunsOnce(): void
    {
        $u = $this->createUser(['score' => 1000]);
        // make the active season due so the cron trigger is also eligible
        $this->db->run("UPDATE seasons SET ends_at = ? WHERE status = 'active'", [Clock::dbOffset('-1 minute')]);
        $jobs = [];
        for ($i = 0; $i < 6; $i++) {
            $jobs[] = ['rollover', ['trigger' => $i % 2 ? 'cron' : 'manual']];
        }
        $out = $this->parallel($jobs);
        $this->assertCount(1, array_filter($out, fn ($r) => $r['ok']), json_encode($out));
        $this->assertSame(500, (int) $this->db->value('SELECT score FROM users WHERE id = ?', [$u['id']]), 'halved exactly once');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM season_rollovers'));
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM seasons'));
    }
}
