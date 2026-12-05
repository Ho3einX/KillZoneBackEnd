<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Factory;
use Tests\TestCase;

final class WalletRoomFinanceTest extends TestCase
{
    use Factory;

    public function testPaidRegistrationExactlyOneDeductionAndIdempotentReplay(): void
    {
        $room = $this->makeRoom(['entry_fee' => 10000, 'player_capacity' => 10]);
        $this->assertSame(1000, $room['platform_fee_per_entry'], 'default platform fee is 10%');
        $u = $this->createUser();
        $this->fund($u, 25000);
        $t = $this->userToken($u);
        $key = ['Idempotency-Key' => 'reg-key-123456'];
        $r1 = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $t, $key);
        $this->assertStatus(201, $r1);
        $r2 = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $t, $key);
        $this->assertSame($r1->status, $r2->status);
        $this->assertSame('true', $r2->headers['Idempotent-Replayed'] ?? null);
        $this->assertSame(15000, $this->available($u));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM journals WHERE type = 'room_entry_fee'"));
        // Same request with a new key: rejected as already registered, still one deduction.
        $this->assertStatus(409, $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $t, $this->idem()));
        $this->assertSame(15000, $this->available($u));
        // Key reuse with a different payload is rejected.
        $this->assertStatus(422, $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', ['slot_number' => 2], $t, $key));
        // Ledger split: pool 9000, platform 1000.
        $row = $this->roomRow($room['id']);
        $ledger = $this->app->get(\App\Modules\Wallet\LedgerService::class);
        $this->assertSame(9000, $ledger->accountBalance('room_pool', (int) $row['id']));
        $this->assertSame(1000, $ledger->accountBalance('platform_revenue'));
        $hist = $this->json($this->call('GET', '/api/v1/wallet/transactions', [], $t))['data']['items'];
        $this->assertSame(-10000, $hist[0]['amount']);
        $this->assertPersian($hist[0]['description']);
        $this->assertLedgerConsistent();
    }

    public function testInsufficientBalanceRejectedWithoutSideEffects(): void
    {
        $room = $this->makeRoom(['entry_fee' => 10000]);
        $u = $this->createUser();
        $this->fund($u, 9999);
        $r = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $this->userToken($u), $this->idem());
        $this->assertStatus(422, $r);
        $this->assertSame('insufficient_balance', $this->json($r)['code']);
        $this->assertSame(9999, $this->available($u));
        $this->assertSame(0, (int) $this->roomRow($room['id'])['registered_count']);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM room_registrations'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM room_slots WHERE user_id IS NOT NULL'));
    }

    public function testRoomSpecificPlatformFeeOverrideAndOwnerDefault(): void
    {
        $this->setting('fees', ['default_platform_fee_bps' => 1500]);
        $r1 = $this->makeRoom(['entry_fee' => 10000]);
        $this->assertSame(1500, $r1['platform_fee_bps']);
        $r2 = $this->makeRoom(['entry_fee' => 10000, 'platform_fee_bps' => 500]);
        $this->assertSame(500, $r2['platform_fee_per_entry']);
        $free = $this->makeRoom(['entry_fee' => 0, 'platform_fee_bps' => 2000]);
        $this->assertSame(0, $free['platform_fee_bps'], 'free rooms never have an entry-fee platform fee');
        $this->expectException(\App\Core\ValidationException::class);
        $this->makeRoom(['entry_fee' => 10000, 'platform_fee_bps' => 3500]); // above Owner max (30%)
    }

    public function testCancellationRefundsAndReversesPlatformFee(): void
    {
        $room = $this->makeRoom(['entry_fee' => 20000, 'player_capacity' => 10]);
        $users = [];
        foreach (range(1, 3) as $i) {
            $u = $this->createUser();
            $this->fund($u, 20000);
            $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class)->registerSolo((int) $u['id'], $room['id'], null, null);
            $users[] = $u;
        }
        $ledger = $this->app->get(\App\Modules\Wallet\LedgerService::class);
        $this->assertSame(6000, $ledger->accountBalance('platform_revenue'));
        [, $tok] = $this->createAdmin(['rooms.cancel']);
        $this->assertStatus(422, $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/cancel', ['reason' => 'test', 'confirm' => false], $tok, $this->idem()));
        $r = $this->call('POST', '/api/v1/admin/rooms/' . $room['id'] . '/cancel', ['reason' => 'server issue', 'confirm' => true], $tok, $this->idem());
        $this->assertStatus(200, $r);
        $this->assertSame(60000, $this->json($r)['data']['refunded_total']);
        foreach ($users as $u) {
            $this->assertSame(20000, $this->available($u));
        }
        $this->assertSame(0, $ledger->accountBalance('platform_revenue'), 'platform fee fully reversed');
        $this->assertSame(0, $ledger->accountBalance('room_pool', (int) $this->roomRow($room['id'])['id']));
        $this->assertSame(3, (int) $this->db->value("SELECT COUNT(*) FROM ledger_entries WHERE entry_type = 'platform_fee_reversal'"));
        // cancelling twice does not refund twice
        $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class)->cancelRoom($this->staffContext(), $room['id'], 'again');
        foreach ($users as $u) {
            $this->assertSame(20000, $this->available($u));
        }
        $this->assertSame(3, (int) $this->db->value("SELECT COUNT(*) FROM notifications WHERE type = 'room_cancelled'"));
        $this->assertLedgerConsistent();
    }

    public function testPartialCancellationRefundPolicy(): void
    {
        $room = $this->makeRoom(['entry_fee' => 10000, 'refund_policy' => ['cancel_refund_bps' => 5000, 'leave_allowed' => false, 'leave_refund_bps' => 0]]);
        $u = $this->createUser();
        $this->fund($u, 10000);
        $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class)->registerSolo((int) $u['id'], $room['id'], null, null);
        $this->assertStatus(422, $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/leave', [], $this->userToken($u), $this->idem()));
        $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class)->cancelRoom($this->staffContext(), $room['id'], 'x');
        $this->assertSame(5000, $this->available($u));
        $ledger = $this->app->get(\App\Modules\Wallet\LedgerService::class);
        $this->assertSame(500, $ledger->accountBalance('platform_revenue'));
        $this->assertSame(4500, $ledger->accountBalance('room_pool', (int) $this->roomRow($room['id'])['id']));
        $this->assertLedgerConsistent();
    }

    public function testUserLeaveRefundAndSeatRelease(): void
    {
        $room = $this->makeRoom(['entry_fee' => 10000, 'player_capacity' => 2]);
        $a = $this->createUser();
        $b = $this->createUser();
        $this->fund($a, 10000);
        $this->fund($b, 10000);
        $svc = $this->app->get(\App\Modules\Rooms\RoomRegistrationService::class);
        $svc->registerSolo((int) $a['id'], $room['id'], null, null);
        $svc->registerSolo((int) $b['id'], $room['id'], null, null);
        $this->assertSame('full', $this->roomRow($room['id'])['status']);
        $r = $this->call('POST', '/api/v1/rooms/' . $room['id'] . '/leave', [], $this->userToken($a), $this->idem());
        $this->assertStatus(200, $r);
        $this->assertSame(10000, $this->available($a));
        $this->assertSame('open', $this->roomRow($room['id'])['status']);
        $this->assertLedgerConsistent();
    }

    public function testTeamRegistrationInsufficientBalanceMemberDoesNotAffectOthers(): void
    {
        $leader = $this->createUser();
        $rich = $this->createUser();
        $poor = $this->createUser();
        $this->fund($leader, 5000);
        $this->fund($rich, 5000);
        $this->fund($poor, 1000);
        $lt = $this->userToken($leader);
        $team = $this->json($this->call('POST', '/api/v1/teams', ['name' => 'Paid3', 'size' => 4], $lt))['data'];
        foreach ([$rich, $poor] as $m) {
            $rid = $this->json($this->call('POST', '/api/v1/teams/join', ['invite_code' => $team['invite_code']], $this->userToken($m)))['data']['request_id'];
            $this->call('POST', "/api/v1/teams/{$team['id']}/join-requests/$rid/approve", [], $lt);
        }
        $room = $this->makeRoom(['team_format' => 'squad', 'player_capacity' => 8, 'entry_fee' => 5000]);
        $res = $this->json($this->call('POST', '/api/v1/rooms/' . $room['id'] . '/team-registrations', ['team_id' => $team['id'], 'slot_number' => 1], $lt, $this->idem()))['data'];
        $this->assertSame('accepted', $res['members'][0]['status']);
        $invRich = $this->json($this->call('GET', '/api/v1/room-invitations', [], $this->userToken($rich)))['data']['items'][0]['id'];
        $invPoor = $this->json($this->call('GET', '/api/v1/room-invitations', [], $this->userToken($poor)))['data']['items'][0]['id'];
        $p = $this->call('POST', "/api/v1/room-invitations/$invPoor/accept", [], $this->userToken($poor), $this->idem());
        $this->assertStatus(422, $p);
        $this->assertSame('insufficient_balance', $this->json($p)['code']);
        $this->assertPersian($this->json($p)['message']);
        $this->assertStatus(200, $this->call('POST', "/api/v1/room-invitations/$invRich/accept", [], $this->userToken($rich), $this->idem()));
        $this->assertSame(0, $this->available($leader));
        $this->assertSame(0, $this->available($rich));
        $this->assertSame(1000, $this->available($poor), 'failed member is never charged');
        $this->assertSame(2, (int) $this->roomRow($room['id'])['registered_count']);
        $n = $this->db->one("SELECT * FROM notifications WHERE recipient_id = ? AND type = 'room_member_failed'", [$leader['id']]);
        $this->assertStringContainsString('موجودی ناکافی', $n['body']);
        $this->assertLedgerConsistent();
    }

    public function testAdminAdjustmentAndReconcileAndCardFlow(): void
    {
        $u = $this->createUser();
        [, $fin] = $this->createAdmin(['wallet.adjust', 'finance.reports', 'cards.review']);
        $r = $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/wallet/adjust', ['amount' => 7000, 'reason' => 'compensation'], $fin, $this->idem());
        $this->assertStatus(200, $r);
        $this->assertSame(7000, $this->available($u));
        $this->assertStatus(422, $this->call('POST', '/api/v1/admin/users/' . $u['public_id'] . '/wallet/adjust', ['amount' => -9000, 'reason' => 'overdraw test'], $fin, $this->idem()));
        $rec = $this->json($this->call('GET', '/api/v1/admin/finance/reconcile', [], $fin))['data'];
        $this->assertTrue($rec['ok']);
        // tamper with a balance directly -> reconciliation detects it
        $this->db->run('UPDATE wallets SET available = available + 1 WHERE user_id = ?', [$u['id']]);
        $this->assertFalse($this->json($this->call('GET', '/api/v1/admin/finance/reconcile', [], $fin))['data']['ok']);
        $this->db->run('UPDATE wallets SET available = available - 1 WHERE user_id = ?', [$u['id']]);

        // card: first card saved after confirmation, change goes to review; never exposed in full
        $t = $this->userToken($u);
        $this->assertStatus(422, $this->call('POST', '/api/v1/wallet/card', ['card_number' => '4111111111111111', 'card_holder' => 'Ali Test', 'confirm' => false], $t));
        $this->assertStatus(422, $this->call('POST', '/api/v1/wallet/card', ['card_number' => '4111111111111112', 'card_holder' => 'Ali Test', 'confirm' => true], $t));
        $ok = $this->call('POST', '/api/v1/wallet/card', ['card_number' => '4111 1111 1111 1111', 'card_holder' => 'Ali Test', 'confirm' => true], $t);
        $this->assertStatus(200, $ok);
        $this->assertSame('411111******1111', $this->json($ok)['data']['card']['masked']);
        $raw = $this->db->one('SELECT card_number_enc FROM users WHERE id = ?', [$u['id']]);
        $this->assertStringNotContainsString('4111111111111111', (string) $raw['card_number_enc']);
        $chg = $this->call('POST', '/api/v1/wallet/card', ['card_number' => '5555555555554444', 'card_holder' => 'Ali Test', 'confirm' => true], $t);
        $this->assertSame('pending_review', $this->json($chg)['data']['status']);
        $reqs = $this->json($this->call('GET', '/api/v1/admin/card-requests', [], $fin))['data']['items'];
        $this->assertSame('555555******4444', $reqs[0]['new_card']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/card-requests/' . $reqs[0]['id'] . '/approve', [], $fin));
        $this->assertSame('555555******4444', $this->json($this->call('GET', '/api/v1/wallet/card', [], $t))['data']['card']['masked']);
        $this->assertStringNotContainsString('5555555555554444', json_encode($this->db->all('SELECT * FROM audit_logs')));
    }
}
