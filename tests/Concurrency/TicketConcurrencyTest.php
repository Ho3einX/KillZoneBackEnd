<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use Tests\Factory;
use Tests\TestCase;

final class TicketConcurrencyTest extends TestCase
{
    use Factory;
    use ConcurrencyHelper;

    public function testOneUnresolvedTicketUnderConcurrentRequests(): void
    {
        $u = $this->createUser();
        $cat = (int) $this->db->value('SELECT id FROM ticket_categories LIMIT 1');
        $jobs = [];
        for ($i = 0; $i < 6; $i++) {
            $jobs[] = ['ticket', ['user_id' => (int) $u['id'], 'category_id' => $cat, 'title' => 'T' . $i, 'body' => 'body']];
        }
        $out = $this->parallel($jobs);
        $this->assertCount(1, array_filter($out, fn ($r) => $r['ok']), json_encode($out));
        foreach ($out as $r) {
            if (!$r['ok']) {
                $this->assertSame('active_ticket_exists', $r['code']);
            }
        }
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM tickets WHERE user_id = ? AND status IN ('pending','open')", [$u['id']]));
    }
}
