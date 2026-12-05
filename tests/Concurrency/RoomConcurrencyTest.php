<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use Tests\Factory;
use Tests\TestCase;

/** Real multi-process races against MySQL/MariaDB row locks and unique constraints. */
final class RoomConcurrencyTest extends TestCase
{
    use Factory;
    use ConcurrencyHelper;

    public function testConcurrentRegistrationAtCapacity(): void
    {
        $room = $this->makeRoom(['player_capacity' => 3]);
        $users = [];
        for ($i = 0; $i < 8; $i++) {
            $users[] = $this->createUser();
        }
        $results = $this->parallel(array_map(fn ($u) => ['register', ['user_id' => (int) $u['id'], 'room' => $room['id']]], $users));
        $ok = array_filter($results, fn ($r) => $r['ok']);
        $this->assertCount(3, $ok, json_encode($results));
        foreach ($results as $r) {
            if (!$r['ok']) {
                $this->assertContains($r['code'], ['room_full', 'registration_closed'], json_encode($r));
            }
        }
        $row = $this->roomRow($room['id']);
        $this->assertSame(3, (int) $row['registered_count']);
        $this->assertSame('full', $row['status']);
        $this->assertSame(3, (int) $this->db->value("SELECT COUNT(*) FROM room_registrations WHERE room_id = ? AND status = 'registered'", [$row['id']]));
        $this->assertSame(3, (int) $this->db->value('SELECT COUNT(*) FROM room_slots WHERE room_id = ? AND user_id IS NOT NULL', [$row['id']]));
    }

    public function testConcurrentSameSeatSelection(): void
    {
        $room = $this->makeRoom(['team_format' => 'duo', 'player_capacity' => 10]);
        $users = [];
        for ($i = 0; $i < 6; $i++) {
            $users[] = $this->createUser();
        }
        $results = $this->parallel(array_map(fn ($u) => ['register', ['user_id' => (int) $u['id'], 'room' => $room['id'], 'slot' => 3, 'seat' => 1]], $users));
        $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        $row = $this->roomRow($room['id']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM room_slots WHERE room_id = ? AND user_id IS NOT NULL', [$row['id']]));
    }

    public function testConcurrentSeatMovesNeverDoubleBook(): void
    {
        $room = $this->makeRoom(['team_format' => 'duo', 'player_capacity' => 10]);
        $svc = $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class);
        $users = [];
        for ($i = 0; $i < 5; $i++) {
            $u = $this->createUser();
            $svc->registerSolo((int) $u['id'], $room['id'], $i + 1, 1);
            $users[] = $u;
        }
        // everyone races for slot 5 seat 2
        $results = $this->parallel(array_map(fn ($u) => ['move', ['user_id' => (int) $u['id'], 'room' => $room['id'], 'slot' => 5, 'seat' => 2]], $users));
        $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        $row = $this->roomRow($room['id']);
        $this->assertSame(5, (int) $this->db->value('SELECT COUNT(*) FROM room_slots WHERE room_id = ? AND user_id IS NOT NULL', [$row['id']]));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM room_slots WHERE room_id = ? AND slot_number = 5 AND seat_number = 2 AND user_id IS NOT NULL', [$row['id']]));
    }
}
