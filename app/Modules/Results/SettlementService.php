<?php

declare(strict_types=1);

namespace App\Modules\Results;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Modules\Notifications\NotificationService;
use App\Modules\Rooms\RoomPresenter;
use App\Modules\Wallet\InsufficientFundsException;
use App\Modules\Wallet\LedgerService;
use App\Repositories\RoomRepository;
use App\Services\AuditService;
use App\Support\Uuid;

/**
 * Prize settlement: preview (no money moves) then finalize (one atomic journal).
 * Duplicate settlement is impossible: UNIQUE(room_id, active_flag), UNIQUE
 * idempotency key, room row lock, and the preview hash must still match.
 */
final class SettlementService
{
    public function __construct(
        private readonly Database $db,
        private readonly RoomRepository $rooms,
        private readonly ResultService $results,
        private readonly LedgerService $ledger,
        private readonly AuditService $audit,
        private readonly NotificationService $notifications,
    ) {
    }

    /** @return array{room:array, calc:array, hash:string, version:int, participants:array, cfg:array} */
    private function compute(array $room): array
    {
        if ($room['status'] !== 'completed') {
            throw ApiException::unprocessable('results.settlement_requires_completed');
        }
        if ($room['payout_model'] === 'none') {
            throw ApiException::unprocessable('results.no_payout');
        }
        $res = $this->results->resultRow((int) $room['id']);
        if (!$res || $res['status'] !== 'published') {
            throw ApiException::unprocessable('results.settlement_requires_completed');
        }
        $cfg = $this->results->cfg($room);
        $participants = $this->results->participants($room);
        $pool = $this->ledger->accountBalance('room_pool', (int) $room['id']);
        $calc = SettlementCalculator::compute($room, $cfg, ResultService::byUserId($participants), json_decode($res['payload'], true), $pool);
        $hash = hash('sha256', json_encode([(int) $res['version'], $pool, $calc['lines'], $calc['budget'], $cfg['remainder_policy'] ?? 'platform']));
        return ['room' => $room, 'calc' => $calc, 'hash' => $hash, 'version' => (int) $res['version'], 'participants' => $participants, 'cfg' => $cfg];
    }

    private function presentCalc(array $c): array
    {
        $byId = ResultService::byUserId($c['participants']);
        $lines = array_map(fn ($l) => [
            'user_id' => $byId[$l['user_id']]['public_id'] ?? null,
            'display_name' => $byId[$l['user_id']]['display_name'] ?? null,
            'amount' => $l['amount'],
            'kind' => $l['kind'],
            'detail' => $l['detail'],
        ], $c['calc']['lines']);
        $perUser = [];
        foreach ($c['calc']['lines'] as $l) {
            $perUser[$l['user_id']] = ($perUser[$l['user_id']] ?? 0) + $l['amount'];
        }
        return [
            'room_id' => $c['room']['public_id'],
            'result_version' => $c['version'],
            'budget' => $c['calc']['budget'],
            'pool_balance' => $c['calc']['pool'],
            'sponsor_amount' => $c['calc']['sponsor'],
            'total_distributed' => $c['calc']['total'],
            'remainder' => $c['calc']['remainder'],
            'rounding_remainder' => $c['calc']['rounding_remainder'],
            'unallocated' => $c['calc']['unallocated'],
            'remainder_policy' => $c['cfg']['remainder_policy'] ?? 'platform',
            'lines' => $lines,
            'per_user_totals' => array_map(fn ($uid, $amt) => ['user_id' => $byId[$uid]['public_id'] ?? null, 'amount' => $amt], array_keys($perUser), $perUser),
            'preview_hash' => $c['hash'],
        ];
    }

    public function preview(string $roomPublicId): array
    {
        $room = $this->rooms->getByPublicId($roomPublicId);
        if ($this->results->activeSettlement((int) $room['id'])) {
            throw ApiException::conflict('results.already_settled');
        }
        return $this->presentCalc($this->compute($room));
    }

    public function finalize(AuthContext $a, string $roomPublicId, string $previewHash, string $idemKey): array
    {
        $out = $this->db->transaction(function () use ($a, $roomPublicId, $previewHash, $idemKey) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            if ($this->results->activeSettlement((int) $room['id'])) {
                throw ApiException::conflict('results.already_settled');
            }
            $c = $this->compute($room);
            if (!hash_equals($c['hash'], $previewHash)) {
                throw ApiException::conflict('results.preview_mismatch');
            }
            $calc = $c['calc'];
            $policy = $c['cfg']['remainder_policy'] ?? 'platform';
            $fromPool = min($calc['pool'], $calc['total']);
            $fromSponsor = $calc['total'] - $fromPool;
            $leftover = $calc['pool'] - $fromPool;
            $toPlatform = $policy === 'platform' ? $leftover : 0;
            $entries = [];
            $name = RoomPresenter::displayName($room);
            foreach ($calc['lines'] as $l) {
                $entries[] = ['account' => 'user_available', 'account_id' => $l['user_id'], 'amount' => $l['amount'], 'entry_type' => match ($l['kind']) { 'kill_reward' => 'kill_reward', 'loser_refund' => 'refund', default => 'prize' }];
            }
            $entries[] = ['account' => 'room_pool', 'account_id' => (int) $room['id'], 'amount' => -($fromPool + $toPlatform), 'entry_type' => 'prize'];
            if ($fromSponsor > 0) {
                $entries[] = ['account' => 'platform_sponsor', 'account_id' => 0, 'amount' => -$fromSponsor, 'entry_type' => 'sponsor_funding'];
            }
            if ($toPlatform > 0) {
                $entries[] = ['account' => 'platform_revenue', 'account_id' => 0, 'amount' => $toPlatform, 'entry_type' => 'settlement_remainder'];
            }
            $settlementKey = 'settlement:' . $room['id'] . ':v' . $c['version'];
            $jid = $this->ledger->post('prize', $entries, [
                'reference_type' => 'room',
                'reference_id' => (int) $room['id'],
                'idempotency_key' => $settlementKey,
                'description_key' => 'wallet.desc.prize',
                'description_params' => ['room' => $name],
                'actor_type' => $a->type,
                'actor_id' => $a->id,
            ]);
            try {
                $sid = $this->db->insert('settlements', [
                    'public_id' => Uuid::v4(),
                    'room_id' => $room['id'],
                    'result_version' => $c['version'],
                    'status' => 'finalized',
                    'active_flag' => 1,
                    'idempotency_key' => $settlementKey . ':' . substr($idemKey, 0, 100),
                    'preview_hash' => $c['hash'],
                    'journal_id' => $jid,
                    'budget' => $calc['budget'],
                    'total_distributed' => $calc['total'],
                    'remainder' => $calc['remainder'],
                    'remainder_policy' => $policy,
                    'breakdown' => json_encode($calc, JSON_UNESCAPED_UNICODE),
                    'created_by' => $a->id,
                    'created_at' => Clock::db(),
                ]);
            } catch (\PDOException $e) {
                if (Database::isDuplicateKey($e)) {
                    throw ApiException::conflict('results.already_settled');
                }
                throw $e;
            }
            $this->audit->log('results.settlement_finalized', 'room', $room['id'], null, ['settlement_id' => $sid, 'journal_id' => $jid, 'total' => $calc['total'], 'remainder' => $calc['remainder'], 'policy' => $policy], [], $a->type, $a->id);
            return ['c' => $c, 'sid' => $sid, 'name' => $name];
        });
        $perUser = [];
        foreach ($out['c']['calc']['lines'] as $l) {
            $perUser[$l['user_id']] = ($perUser[$l['user_id']] ?? 0) + $l['amount'];
        }
        foreach ($perUser as $uid => $amt) {
            $this->notifications->notifyUser($uid, 'prize_paid', ['amount' => number_format($amt), 'room' => $out['name']], 'wallet', null);
        }
        return $this->presentCalc($out['c']) + ['settlement_id' => $this->db->value('SELECT public_id FROM settlements WHERE id = ?', [$out['sid']])];
    }

    /** Reverse a finalized settlement with a mirror journal (caller holds the room lock). */
    public function reverseLocked(AuthContext $a, array $room, array $settlement, string $reason): void
    {
        try {
            $rev = $this->ledger->reverse((int) $settlement['journal_id'], 'settlement-reversal:' . $settlement['id'], 'wallet.desc.reversal', ['room' => RoomPresenter::displayName($room)]);
        } catch (InsufficientFundsException) {
            throw new ApiException('results.correction_insufficient', 409, [], [], 'correction_insufficient_funds');
        }
        $this->db->update('settlements', [
            'status' => 'reversed', 'active_flag' => null, 'reversal_journal_id' => $rev,
            'reversed_by' => $a->id, 'reversed_at' => Clock::db(), 'reverse_reason' => $reason,
        ], 'id = ?', [$settlement['id']]);
        $this->audit->log('results.settlement_reversed', 'room', $room['id'], ['settlement_id' => (int) $settlement['id']], ['reversal_journal_id' => $rev], ['reason' => $reason]);
    }

    public function history(string $roomPublicId): array
    {
        $room = $this->rooms->getByPublicId($roomPublicId);
        return array_map(fn ($s) => [
            'id' => $s['public_id'], 'result_version' => (int) $s['result_version'], 'status' => $s['status'],
            'budget' => (int) $s['budget'], 'total_distributed' => (int) $s['total_distributed'], 'remainder' => (int) $s['remainder'],
            'remainder_policy' => $s['remainder_policy'], 'created_by' => (int) $s['created_by'], 'created_at' => Clock::iso($s['created_at']),
            'reversed_at' => Clock::iso($s['reversed_at']), 'reverse_reason' => $s['reverse_reason'],
        ], $this->db->all('SELECT * FROM settlements WHERE room_id = ? ORDER BY id', [$room['id']]));
    }
}
