<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Uuid;
use Tests\Factory;
use Tests\TestCase;

final class DepositsWithdrawalsTest extends TestCase
{
    use Factory;

    private function deposit(array $u, int $amount, string $ref): array
    {
        $r = $this->call('POST', '/api/v1/deposits', ['amount' => $amount, 'transfer_reference' => $ref, 'receipt_file_id' => $this->receipt($u), 'source_card_last4' => '1234'], $this->userToken($u), $this->idem());
        $this->assertStatus(201, $r);
        return $this->json($r)['data'];
    }

    public function testDepositApprovalCreditsOnceAndDuplicatesRejected(): void
    {
        $u = $this->createUser();
        $d = $this->deposit($u, 50000, 'TRX-1001');
        $this->assertSame('pending', $d['status']);
        $this->assertSame(0, $this->available($u), 'no credit before approval');
        // duplicate reference rejected
        $dup = $this->call('POST', '/api/v1/deposits', ['amount' => 50000, 'transfer_reference' => 'trx-1001', 'receipt_file_id' => $this->receipt($u)], $this->userToken($u), $this->idem());
        $this->assertStatus(409, $dup);
        [, $fin] = $this->createAdmin(['deposits.review']);
        [, $none] = $this->createAdmin(['users.view']);
        $this->assertStatus(403, $this->call('POST', '/api/v1/admin/deposits/' . $d['id'] . '/approve', [], $none, $this->idem()));
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/deposits/' . $d['id'] . '/approve', [], $fin, $this->idem()));
        $this->assertSame(50000, $this->available($u));
        $again = $this->call('POST', '/api/v1/admin/deposits/' . $d['id'] . '/approve', [], $fin, $this->idem());
        $this->assertStatus(409, $again);
        $this->assertPersian($this->json($again)['message']);
        $this->assertSame(50000, $this->available($u));
        $this->assertStatus(409, $this->call('POST', '/api/v1/admin/deposits/' . $d['id'] . '/reject', ['reason' => 'too late'], $fin, $this->idem()));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM journals WHERE type = 'deposit'"));
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM notifications WHERE type = 'deposit_approved'"));
        $this->assertLedgerConsistent();
    }

    public function testRejectedDepositNoCreditAndReferenceReusable(): void
    {
        $u = $this->createUser();
        $d = $this->deposit($u, 30000, 'REF-77');
        [, $fin] = $this->createAdmin(['deposits.review']);
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/deposits/' . $d['id'] . '/reject', ['reason' => 'مبلغ نادرست'], $fin, $this->idem()));
        $this->assertSame(0, $this->available($u));
        $this->deposit($u, 30000, 'REF-77');
    }

    public function testDepositAmountLimitsAndModuleSwitch(): void
    {
        $u = $this->createUser();
        $r = $this->call('POST', '/api/v1/deposits', ['amount' => 100, 'transfer_reference' => 'X-1234', 'receipt_file_id' => $this->receipt($u)], $this->userToken($u), $this->idem());
        $this->assertStatus(422, $r);
        $this->setting('modules', ['deposits' => false]);
        $this->assertStatus(503, $this->call('POST', '/api/v1/deposits', ['amount' => 20000, 'transfer_reference' => 'X-1235', 'receipt_file_id' => $this->receipt($u)], $this->userToken($u), $this->idem()));
    }

    public function testWithdrawalMinimumRulesAreSeparate(): void
    {
        $poor = $this->createUser(['card_number_enc' => 'x', 'card_confirmed_at' => '2026-01-01 00:00:00', 'card_masked' => '411111******1111', 'card_holder' => 'A']);
        $this->fund($poor, 4999);
        $r = $this->call('POST', '/api/v1/withdrawals', ['amount' => 25000], $this->userToken($poor), $this->idem());
        $this->assertStatus(422, $r);
        $this->assertSame('balance_too_low', $this->json($r)['code']);

        $u = $this->createUser();
        $t = $this->userToken($u);
        $this->call('POST', '/api/v1/wallet/card', ['card_number' => '4111111111111111', 'card_holder' => 'Ali', 'confirm' => true], $t);
        $this->fund($u, 5000);
        // balance rule satisfied (5000 >= 5000) but amount rule fails independently
        $r = $this->call('POST', '/api/v1/withdrawals', ['amount' => 5000], $t, $this->idem());
        $this->assertSame('amount_too_low', $this->json($r)['code']);
        $this->fund($u, 45000);
        $exact = $this->call('POST', '/api/v1/withdrawals', ['amount' => 20000], $t, $this->idem());
        $this->assertStatus(422, $exact);
        $this->assertSame('amount_too_low', $this->json($exact)['code'], 'exactly 20,000 is invalid');
        $this->assertPersian($this->json($exact)['message']);
        $ok = $this->call('POST', '/api/v1/withdrawals', ['amount' => 20001], $t, $this->idem());
        $this->assertStatus(201, $ok);
        $this->assertSame(29999, $this->available($u));
        $this->assertSame(20001, $this->reserved($u));
        $over = $this->call('POST', '/api/v1/withdrawals', ['amount' => 30000], $t, $this->idem());
        $this->assertSame('insufficient_balance', $this->json($over)['code']);
    }

    public function testWithdrawalReservationRejectionReleaseAndCompletion(): void
    {
        $u = $this->createUser();
        $t = $this->userToken($u);
        $this->call('POST', '/api/v1/wallet/card', ['card_number' => '4111111111111111', 'card_holder' => 'Ali', 'confirm' => true], $t);
        $this->fund($u, 100000);
        $w1 = $this->json($this->call('POST', '/api/v1/withdrawals', ['amount' => 30000], $t, $this->idem()))['data'];
        $this->assertSame('411111******1111', $w1['destination']['masked']);
        $this->assertSame(70000, $this->available($u));
        [, $rev] = $this->createAdmin(['withdrawals.review']);
        [, $proc] = $this->createAdmin(['withdrawals.process']);
        // reserved funds cannot be spent elsewhere
        $room = $this->makeRoom(['entry_fee' => 80000]);
        $this->assertSame('insufficient_balance', $this->json($this->call('POST', '/api/v1/rooms/' . $room['id'] . '/register', [], $t, $this->idem()))['code']);
        // rejection releases
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/withdrawals/' . $w1['id'] . '/reject', ['reason' => 'card mismatch'], $rev, $this->idem()));
        $this->assertSame(100000, $this->available($u));
        $this->assertSame(0, $this->reserved($u));
        $this->assertStatus(409, $this->call('POST', '/api/v1/admin/withdrawals/' . $w1['id'] . '/reject', ['reason' => 'again'], $rev, $this->idem()));
        // full flow to completion
        $w2 = $this->json($this->call('POST', '/api/v1/withdrawals', ['amount' => 40000], $t, $this->idem()))['data'];
        $this->assertStatus(403, $this->call('POST', '/api/v1/admin/withdrawals/' . $w2['id'] . '/approve', [], $proc, $this->idem()));
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/withdrawals/' . $w2['id'] . '/approve', [], $rev, $this->idem()));
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/withdrawals/' . $w2['id'] . '/processing', [], $proc, $this->idem()));
        $dest = $this->json($this->call('GET', '/api/v1/admin/withdrawals/' . $w2['id'] . '/destination', [], $proc))['data'];
        $this->assertSame('4111111111111111', $dest['card_number']);
        $this->assertStatus(403, $this->call('GET', '/api/v1/admin/withdrawals/' . $w2['id'] . '/destination', [], $rev));
        $list = json_encode($this->json($this->call('GET', '/api/v1/admin/withdrawals', [], $rev))['data']);
        $this->assertStringNotContainsString('4111111111111111', $list, 'admin lists are masked');
        $this->assertStatus(200, $this->call('POST', '/api/v1/admin/withdrawals/' . $w2['id'] . '/complete', ['payout_reference' => 'PAY-1'], $proc, $this->idem()));
        $this->assertSame(60000, $this->available($u));
        $this->assertSame(0, $this->reserved($u));
        // user cancel of pending
        $w3 = $this->json($this->call('POST', '/api/v1/withdrawals', ['amount' => 25000], $t, $this->idem()))['data'];
        $this->assertStatus(200, $this->call('POST', '/api/v1/withdrawals/' . $w3['id'] . '/cancel', [], $t, $this->idem()));
        $this->assertSame(60000, $this->available($u));
        $this->assertLedgerConsistent();
    }

    public function testDestinationPolicyRegisteredOnly(): void
    {
        $u = $this->createUser();
        $t = $this->userToken($u);
        $this->fund($u, 100000);
        $this->assertSame('no_card', $this->json($this->call('POST', '/api/v1/withdrawals', ['amount' => 30000], $t, $this->idem()))['code']);
        $this->assertStatus(201, $this->call('POST', '/api/v1/withdrawals', ['amount' => 30000, 'card_number' => '5555555555554444', 'card_holder' => 'Ali'], $t, $this->idem()));
        $this->setting('wallet', ['destination_policy' => 'registered_card_only']);
        $this->assertStatus(422, $this->call('POST', '/api/v1/withdrawals', ['amount' => 30000, 'card_number' => '5555555555554444', 'card_holder' => 'Ali'], $t, $this->idem()));
    }
}
