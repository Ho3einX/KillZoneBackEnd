<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Clock;
use Tests\Factory;
use Tests\TestCase;

final class RoomsTest extends TestCase
{
    use Factory;

    public function testCreateRoomDisplayNameCodeAndPermissions(): void
    {
        [, $noPerm] = $this->createAdmin(['rooms.view']);
        [, $creator] = $this->createAdmin(['rooms.create', 'rooms.view']);
        $body = ['game_type' => 'battle_royale', 'team_format' => 'squad', 'player_capacity' => 100, 'entry_fee' => 0, 'payout_model' => 'none', 'start_mode' => 'manual', 'publish' => true];
        $this->assertStatus(403, $this->call('POST', '/api/v1/admin/rooms', $body, $noPerm));
        $r = $this->call('POST', '/api/v1/admin/rooms', $body, $creator);
        $this->assertStatus(201, $r);
        $d = $this->json($r)['data'];
        $this->assertMatchesRegularExpression('/^Battle Royale \| ([1-9]\d)$/', $d['display_name']);
        $this->assertGreaterThanOrEqual(10, $d['code']);
        $this->assertLessThanOrEqual(99, $d['code']);
        $this->assertSame(25, $d['slot_count']);
        $this->assertSame(4, $d['slot_size']);
        $this->assertSame(100, (int) $this->db->value('SELECT COUNT(*) FROM room_slots rs JOIN rooms r ON r.id = rs.room_id WHERE r.public_id = ?', [$d['id']]));
        $this->assertTrue(\App\Support\Uuid::isValid($d['id']), 'internal id is a non-guessable UUID');
        // invalid capacity for format
        $bad = $this->call('POST', '/api/v1/admin/rooms', array_merge($body, ['player_capacity' => 10]), $creator);
        $this->assertStatus(422, $bad);
        $this->assertArrayHasKey('player_capacity', $this->json($bad)['errors']);
        // platform fee bounds
        $bad2 = $this->call('POST', '/api/v1/admin/rooms', array_merge($body, ['entry_fee' => 10000, 'platform_fee_bps' => 9000]), $creator);
        $this->assertStatus(422, $bad2);
        // assists rejected in payout config
        $bad3 = $this->call('POST', '/api/v1/admin/rooms', array_merge($body, ['payout_model' => 'kill_based', 'entry_fee' => 5000, 'payout_config' => ['per_kill_amount' => 1000, 'budget' => 10000, 'assist_amount' => 500]]), $creator);
        $this->assertStatus(422, $bad3);
    }

    public function testRoomCodesUniqueAmongActiveAndExhaustion(): void
    {
        $codes = [];
        for ($i = 0; $i < 90; $i++) {
            $codes[] = $this->makeRoom(['player_capacity' => 2])['code'];
        }
        sort($codes);
        $this->assertSame(range(10, 99), $codes);
        try {
            $this->makeRoom(['player_capacity' => 2]);
            $this->fail('expected exhaustion');
        } catch (\App\Core\ApiException $e) {
            $this->assertSame('rooms.codes_exhausted', $e->messageKey);
        }
        $this->assertGreaterThan(0, (int) $this->db->value("SELECT COUNT(*) FROM notifications WHERE type = 'room_codes_exhausted'"));
        // cancelling a room frees its code; history keeps the old code
        $first = $this->db->one('SELECT public_id, display_code FROM rooms ORDER BY id LIMIT 1');
        $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class)->cancelRoom($this->staffContext(), $first['public_id'], 'test');
        $new = $this->makeRoom(['player_capacity' => 2]);
        $this->assertSame((int) $first['display_code'], $new['code']);
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM rooms WHERE display_code = ?', [$first['display_code']]));
    }

    public function testFreeRoomRegistrationNoWalletDeduction(): void
    {
        $room = $this->makeRoom(['team_format' => 'solo', 'player_capacity' => 4]);
        $u = $this->createUser();
        $t = $this->userToken($u);
        $r = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $t, $this->idem());
        $this->assertStatus(201, $r);
        $this->assertSame(0, $this->json($r)['data']['entry_fee_paid']);
        if ($this->db->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'ledger_entries'")) {
            $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM ledger_entries'));
            $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM journals'));
        }
        $detail = $this->json($this->call('GET', '/api/v1/rooms/' . $room['id'], [], $t))['data'];
        $this->assertNotNull($detail['my_registration']);
        $this->assertSame(1, $detail['registered_count']);
        // double registration rejected
        $r2 = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $t, $this->idem());
        $this->assertStatus(409, $r2);
        $this->assertSame('already_registered', $this->json($r2)['code']);
    }

    public function testCapacityFullStatusAndDraftInvisible(): void
    {
        $draft = $this->makeRoom([], false);
        $u = $this->createUser();
        $t = $this->userToken($u);
        $this->assertStatus(404, $this->call('GET', '/api/v1/rooms/' . $draft['id'], [], $t));
        $ids = array_column($this->json($this->call('GET', '/api/v1/rooms', [], $t))['data']['items'], 'id');
        $this->assertNotContains($draft['id'], $ids);

        $room = $this->makeRoom(['player_capacity' => 2]);
        foreach ([$this->createUser(), $this->createUser()] as $p) {
            $this->assertStatus(201, $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $this->userToken($p), $this->idem()));
        }
        $this->assertSame('full', $this->roomRow($room['id'])['status']);
        $r = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $t, $this->idem());
        $this->assertStatus(409, $r);
        $this->assertSame('room_full', $this->json($r)['code']);
    }

    public function testSlotMovementBeforeStartAndLockedAfterLive(): void
    {
        $room = $this->makeRoom(['team_format' => 'duo', 'player_capacity' => 4]);
        $a = $this->createUser();
        $b = $this->createUser();
        $ta = $this->userToken($a);
        $tb = $this->userToken($b);
        $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', ['slot_number' => 1, 'seat_number' => 1], $ta, $this->idem());
        $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', ['slot_number' => 2, 'seat_number' => 1], $tb, $this->idem());
        // seat taken
        $r = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/slots/move', ['slot_number' => 2, 'seat_number' => 1], $ta);
        $this->assertStatus(409, $r);
        // move into the other slot's free seat (another "team's" slot)
        $this->assertStatus(200, $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/slots/move', ['slot_number' => 2, 'seat_number' => 2], $ta));
        $slots = $this->json($this->call('GET', '/api/v1/rooms/' . $room['id'] . '/slots', [], $ta))['data']['slots'];
        $this->assertTrue($slots[1]['seats'][1]['occupied']);
        $this->assertFalse($slots[0]['seats'][0]['occupied']);
        // start -> movement locked
        [, $starter] = $this->createAdmin(['rooms.start']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/start', [], $starter));
        $r = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/slots/move', ['slot_number' => 1, 'seat_number' => 1], $ta);
        $this->assertStatus(422, $r);
        $this->assertPersian($this->json($r)['message']);
        $this->assertSame(2, (int) $this->db->value("SELECT COUNT(*) FROM notifications WHERE type = 'room_started'"));
    }

    public function testScheduledRoomStartsByCronEvenIfNotFullAndIdempotent(): void
    {
        Clock::freeze();
        $room = $this->makeRoom(['start_mode' => 'scheduled', 'start_at' => Clock::dbOffset('+1 hour'), 'player_capacity' => 10]);
        $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $this->userToken($this->createUser()), $this->idem());
        $runner = $this->app->get(\App\Services\CronRunner::class);
        $this->assertSame(0, $runner->run(['rooms'])['rooms']['started']);
        Clock::advance('+61 minutes');
        $res = $runner->run(['rooms']);
        $this->assertSame(1, $res['rooms']['started']);
        $this->assertSame('live', $this->roomRow($room['id'])['status']);
        $this->assertSame(0, $runner->run(['rooms'])['rooms']['started']);
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM room_status_history h JOIN rooms r ON r.id = h.room_id WHERE r.public_id = ? AND h.to_status = 'live'", [$room['id']]));
    }

    public function testCronLockPreventsDuplicateExecution(): void
    {
        $locks = $this->app->get(\App\Services\CronLock::class);
        $tok = $locks->acquire('cron:rooms', 60);
        $this->assertNotNull($tok);
        $this->assertSame('locked', $this->app->get(\App\Services\CronRunner::class)->run(['rooms'])['rooms']);
        $locks->release('cron:rooms', $tok);
        $this->assertIsArray($this->app->get(\App\Services\CronRunner::class)->run(['rooms'])['rooms']);
    }

    public function testEditsLockedAfterFirstRegistration(): void
    {
        [, $editor] = $this->createAdmin(['rooms.update', 'rooms.view']);
        $room = $this->makeRoom(['player_capacity' => 10]);
        $this->assertStatus(200, $this->call('PATCH', '/api/v1/admin/rooms/' . $room['id'], ['player_capacity' => 20], $editor));
        $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $this->userToken($this->createUser()), $this->idem());
        $r = $this->call('PATCH', '/api/v1/admin/rooms/' . $room['id'], ['entry_fee' => 5000], $editor);
        $this->assertStatus(422, $r);
        $this->assertStatus(422, $this->call('PATCH', '/api/v1/admin/rooms/' . $room['id'], ['player_capacity' => 30], $editor));
        $ok = $this->call('PATCH', '/api/v1/admin/rooms/' . $room['id'], ['description' => 'توضیح جدید'], $editor);
        $this->assertStatus(200, $ok);
        $this->assertSame(3, (int) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action IN ('rooms.created','rooms.updated')"));
    }

    public function testTeamRegistrationFreeRoomOneRejectsOthersSucceed(): void
    {
        $leader = $this->createUser();
        $members = [$this->createUser(), $this->createUser(), $this->createUser()];
        $teamId = $this->buildTeam($leader, $members, 4);
        $room = $this->makeRoom(['team_format' => 'squad', 'player_capacity' => 8]);
        $lt = $this->userToken($leader);
        $r = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/team-registrations', ['team_id' => $teamId, 'slot_number' => 2], $lt, $this->idem());
        $this->assertStatus(201, $r);
        $res = $this->json($r)['data']['members'];
        $this->assertSame('accepted', $res[0]['status'], 'leader auto-accepts');
        $invs = [];
        foreach ($members as $m) {
            $list = $this->json($this->call('GET', '/api/v1/room-invitations', [], $this->userToken($m)))['data']['items'];
            $this->assertCount(1, $list);
            $invs[] = $list[0]['id'];
        }
        $this->assertStatus(200, $this->call('POST', "/api/v1/room-invitations/{$invs[0]}/accept", [], $this->userToken($members[0]), $this->idem()));
        $this->assertStatus(200, $this->call('POST', "/api/v1/room-invitations/{$invs[1]}/reject", [], $this->userToken($members[1])));
        $this->assertStatus(200, $this->call('POST', "/api/v1/room-invitations/{$invs[2]}/accept", [], $this->userToken($members[2]), $this->idem()));
        // 3 registered, all in slot 2
        $seats = $this->db->all('SELECT s.slot_number FROM room_slots s JOIN rooms r ON r.id = s.room_id WHERE r.public_id = ? AND s.user_id IS NOT NULL', [$room['id']]);
        $this->assertCount(3, $seats);
        $this->assertSame([2, 2, 2], array_map(fn ($s) => (int) $s['slot_number'], $seats));
        // rejected member is NOT a participant
        $this->assertNull($this->db->value("SELECT id FROM room_registrations WHERE user_id = ? AND status = 'registered'", [$members[1]['id']]));
        // leader notified about the failure with a safe reason
        $n = $this->db->one("SELECT * FROM notifications WHERE recipient_id = ? AND type = 'room_member_failed'", [$leader['id']]);
        $this->assertNotNull($n);
        $this->assertStringContainsString('رد', $n['body']);
        // re-accepting is idempotent (no double registration)
        $this->call('POST', "/api/v1/room-invitations/{$invs[0]}/accept", [], $this->userToken($members[0]), $this->idem());
        $this->assertSame(3, (int) $this->db->value("SELECT COUNT(*) FROM room_registrations WHERE status = 'registered'"));
        // team cannot be deleted / member cannot leave while participating
        $this->assertStatus(409, $this->call('POST', "/api/v1/teams/$teamId/leave", [], $this->userToken($members[0])));
        $this->assertStatus(409, $this->call('DELETE', "/api/v1/teams/$teamId", ['confirm_name' => 'TeamX'], $lt));
        // member who is not registered (rejected) may leave
        $this->assertStatus(200, $this->call('POST', "/api/v1/teams/$teamId/leave", [], $this->userToken($members[1])));
    }

    private function buildTeam(array $leader, array $members, int $size): string
    {
        $lt = $this->userToken($leader);
        $team = $this->json($this->call('POST', '/api/v1/teams', ['name' => 'TeamX', 'size' => $size], $lt))['data'];
        foreach ($members as $m) {
            $rid = $this->json($this->call('POST', '/api/v1/teams/join', ['invite_code' => $team['invite_code']], $this->userToken($m)))['data']['request_id'];
            $this->call('POST', "/api/v1/teams/{$team['id']}/join-requests/$rid/approve", [], $lt);
        }
        return $team['id'];
    }

    public function testRestrictionBlocksRoomJoin(): void
    {
        $room = $this->makeRoom();
        $u = $this->createUser();
        [, $a] = $this->createAdmin(['users.restrict']);
        $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/restrictions', ['type' => 'join_rooms', 'reason' => 'abuse'], $a);
        $r = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $this->userToken($u), $this->idem());
        $this->assertStatus(403, $r);
        $this->assertSame('restricted', $this->json($r)['code']);
    }

    public function testModuleDisabledBlocksNewRegistrations(): void
    {
        $room = $this->makeRoom();
        $this->setting('modules', ['rooms' => false]);
        $r = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $this->userToken($this->createUser()), $this->idem());
        $this->assertStatus(503, $r);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM rooms'), 'records untouched');
    }
}
