<?php

declare(strict_types=1);

namespace Tests\Concurrency;

use Tests\Factory;
use Tests\TestCase;

final class FinanceConcurrencyTest extends TestCase
{
    use Factory;
    use ConcurrencyHelper;

    public function testConcurrentDepositApprovalCreditsExactlyOnce(): void
    {
        $u = $this->createUser();
        $d = $this->app->get(\App\Modules\Deposits\DepositService::class)->create((int) $u['id'], ['amount' => 40000, 'transfer_reference' => 'PAR-1', 'receipt_file_id' => \App\Support\Uuid::v4()]);
        [$owner] = $this->createOwner();
        $results = $this->parallel(array_fill(0, 6, ['deposit_approve', ['admin_id' => (int) $owner['id'], 'deposit' => $d['id']]]));
        $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        foreach ($results as $r) {
            if (!$r['ok']) {
                $this->assertSame('conflict', $r['code']);
            }
        }
        $this->assertSame(40000, $this->available($u));
        $this->assertLedgerConsistent();
    }

    public function testConcurrentWithdrawalsNeverOverdraw(): void
    {
        $u = $this->createUser(['card_number_enc' => 'v1:x', 'card_confirmed_at' => '2026-01-01 00:00:00', 'card_masked' => '411111******1111', 'card_holder' => 'A']);
        $this->fund($u, 50000);
        $results = $this->parallel(array_fill(0, 6, ['withdraw', ['user_id' => (int) $u['id'], 'amount' => 21000]]));
        $this->assertCount(2, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        $this->assertSame(8000, $this->available($u));
        $this->assertSame(42000, $this->reserved($u));
        $this->assertLedgerConsistent();
    }

    public function testConcurrentPaidRegistrationsChargeEachOnce(): void
    {
        $room = $this->makeRoom(['entry_fee' => 10000, 'player_capacity' => 2]);
        $users = [];
        for ($i = 0; $i < 5; $i++) {
            $u = $this->createUser();
            $this->fund($u, 10000);
            $users[] = $u;
        }
        $results = $this->parallel(array_map(fn ($u) => ['register', ['user_id' => (int) $u['id'], 'room' => $room['id']]], $users));
        $this->assertCount(2, array_filter($results, fn ($r) => $r['ok']));
        $charged = array_sum(array_map(fn ($u) => 10000 - $this->available($u), $users));
        $this->assertSame(20000, $charged);
        $this->assertLedgerConsistent();
    }
}
