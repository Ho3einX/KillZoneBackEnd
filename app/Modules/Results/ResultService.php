<?php

declare(strict_types=1);

namespace App\Modules\Results;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Container;
use App\Core\Database;
use App\Core\Lang;
use App\Modules\Notifications\NotificationService;
use App\Modules\Rooms\RoomPresenter;
use App\Repositories\RoomRepository;
use App\Services\AuditService;

/**
 * Manual result entry: draft -> published. Published results change only via
 * the correction workflow (results.correct permission + reason), which reverses
 * any finalized settlement through new ledger journals (never editing old rows).
 */
final class ResultService
{
    public function __construct(
        private readonly Database $db,
        private readonly RoomRepository $rooms,
        private readonly AuditService $audit,
        private readonly NotificationService $notifications,
        private readonly Container $container,
    ) {
    }

    /** @return array<string, array> participants keyed by user public id */
    public function participants(array $room): array
    {
        $rows = $this->db->all(
            "SELECT rr.id registration_id, rr.user_id, rr.absent, rr.entry_fee_paid, rr.team_id, s.slot_number, u.public_id, u.display_name
             FROM room_registrations rr JOIN users u ON u.id = rr.user_id
             LEFT JOIN room_slots s ON s.registration_id = rr.id
             WHERE rr.room_id = ? AND rr.status = 'registered' ORDER BY rr.user_id",
            [$room['id']]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r['public_id']] = [
                'user_id' => (int) $r['user_id'],
                'registration_id' => (int) $r['registration_id'],
                'slot_number' => (int) $r['slot_number'],
                'absent' => (bool) $r['absent'],
                'fee' => (int) $r['entry_fee_paid'],
                'public_id' => $r['public_id'],
                'display_name' => $r['display_name'],
                'team_id' => $r['team_id'] !== null ? (int) $r['team_id'] : null,
            ];
        }
        return $out;
    }

    public static function byUserId(array $participants): array
    {
        $o = [];
        foreach ($participants as $p) {
            $o[$p['user_id']] = $p;
        }
        return $o;
    }

    public function resultRow(int $roomId, bool $forUpdate = false): ?array
    {
        return $this->db->one('SELECT * FROM room_results WHERE room_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$roomId]);
    }

    public function activeSettlement(int $roomId): ?array
    {
        return $this->db->one("SELECT * FROM settlements WHERE room_id = ? AND status = 'finalized'", [$roomId]);
    }

    public function cfg(array $room): array
    {
        return json_decode((string) $room['payout_config'], true) ?: [];
    }

    private function revision(int $resultId, int $version, string $action, string $status, array $payload, AuthContext $a, ?string $reason): void
    {
        $this->db->insert('room_result_revisions', [
            'result_id' => $resultId, 'version' => $version, 'action' => $action, 'status' => $status,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'actor_type' => $a->type, 'actor_id' => $a->id,
            'reason' => $reason, 'created_at' => Clock::db(),
        ]);
    }

    /** Converts internal user ids in a normalized payload back to public ids for API output. */
    public function presentPayload(array $payload, array $participants): array
    {
        $map = [];
        foreach ($participants as $pub => $p) {
            $map[$p['user_id']] = $pub;
        }
        $conv = function ($v) use (&$conv, $map) {
            if (!is_array($v)) {
                return $v;
            }
            $o = [];
            foreach ($v as $k => $x) {
                $o[$k] = ($k === 'user_id' && is_int($x)) ? ($map[$x] ?? null) : $conv($x);
            }
            return $o;
        };
        $out = $conv($payload);
        if (!empty($out['team_members_custom'])) {
            $out['team_members_custom'] = array_map(fn ($slot, $members) => ['slot_number' => (int) $slot, 'members' => $members], array_keys($out['team_members_custom']), $out['team_members_custom']);
        }
        return $out;
    }

    public function get(string $roomPublicId, bool $staff): array
    {
        $room = $this->rooms->getByPublicId($roomPublicId);
        $res = $this->resultRow((int) $room['id']);
        if (!$staff && (!$res || $res['status'] !== 'published')) {
            throw ApiException::notFound();
        }
        $participants = $this->participants($room);
        $out = [
            'room' => ['id' => $room['public_id'], 'display_name' => RoomPresenter::displayName($room), 'status' => $room['status'], 'payout_model' => $room['payout_model']],
            'result' => $res ? [
                'status' => $res['status'],
                'status_label' => Lang::label('result_status', $res['status']),
                'version' => (int) $res['version'],
                'payload' => $this->presentPayload(json_decode($res['payload'], true), $participants),
                'published_at' => Clock::iso($res['published_at']),
                'updated_at' => Clock::iso($res['updated_at']),
            ] : null,
            'participants' => array_values(array_map(fn ($p) => [
                'user_id' => $p['public_id'], 'display_name' => $p['display_name'], 'slot_number' => $p['slot_number'], 'absent' => $p['absent'],
            ], $participants)),
        ];
        if ($staff) {
            $s = $this->activeSettlement((int) $room['id']);
            $out['settlement'] = $s ? ['id' => $s['public_id'], 'status' => $s['status'], 'total_distributed' => (int) $s['total_distributed'], 'remainder' => (int) $s['remainder'], 'created_at' => Clock::iso($s['created_at'])] : null;
            $out['result']['entered_by'] = $res ? (int) $res['entered_by'] : null;
            $out['result']['edited_by'] = $res && $res['edited_by'] !== null ? (int) $res['edited_by'] : null;
        }
        return $out;
    }

    private function assertRoomPlayed(array $room): void
    {
        if (!in_array($room['status'], ['live', 'completed'], true)) {
            throw ApiException::unprocessable('results.room_not_completed');
        }
    }

    public function saveDraft(AuthContext $a, string $roomPublicId, array $payload): array
    {
        $this->db->transaction(function () use ($a, $roomPublicId, $payload) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            $this->assertRoomPlayed($room);
            $existing = $this->resultRow((int) $room['id'], true);
            if ($existing && $existing['status'] !== 'draft') {
                throw ApiException::conflict('results.not_draft');
            }
            $norm = ResultValidator::normalize($room, $this->cfg($room), $this->participants($room), $payload);
            $now = Clock::db();
            if ($existing) {
                $this->db->update('room_results', ['payload' => json_encode($norm, JSON_UNESCAPED_UNICODE), 'edited_by' => $a->id, 'updated_at' => $now], 'id = ?', [$existing['id']]);
                $id = (int) $existing['id'];
            } else {
                $id = $this->db->insert('room_results', ['room_id' => $room['id'], 'status' => 'draft', 'version' => 1, 'payload' => json_encode($norm, JSON_UNESCAPED_UNICODE), 'entered_by' => $a->id, 'created_at' => $now, 'updated_at' => $now]);
            }
            $this->revision($id, 1, 'save_draft', 'draft', $norm, $a, null);
            $this->audit->log('results.draft_saved', 'room', $room['id'], $existing ? json_decode($existing['payload'], true) : null, $norm);
        });
        return $this->get($roomPublicId, true);
    }

    public function markAbsence(AuthContext $a, string $roomPublicId, array $userPublicIds, bool $absent): array
    {
        $this->db->transaction(function () use ($a, $roomPublicId, $userPublicIds, $absent) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            if (!in_array($room['status'], ['live', 'completed'], true)) {
                throw ApiException::unprocessable('rooms.not_live_or_completed');
            }
            $res = $this->resultRow((int) $room['id']);
            if ($res && $res['status'] === 'published') {
                throw ApiException::conflict('results.not_draft');
            }
            $participants = $this->participants($room);
            foreach ($userPublicIds as $pub) {
                if (!isset($participants[$pub])) {
                    throw ApiException::unprocessable('results.invalid_participant', ['user' => (string) $pub]);
                }
                $this->db->update('room_registrations', ['absent' => $absent ? 1 : 0, 'absent_marked_by' => $a->id, 'absent_marked_at' => Clock::db()], 'id = ?', [$participants[$pub]['registration_id']]);
            }
            $this->audit->log('results.absence_marked', 'room', $room['id'], null, ['users' => $userPublicIds, 'absent' => $absent]);
        });
        return $this->get($roomPublicId, true);
    }

    private function scores(): ?object
    {
        return class_exists(\App\Modules\Rankings\ScoreService::class) ? $this->container->get(\App\Modules\Rankings\ScoreService::class) : null;
    }

    public function publish(AuthContext $a, string $roomPublicId): array
    {
        [$room, $userIds] = $this->db->transaction(function () use ($a, $roomPublicId) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            if ($room['status'] !== 'completed') {
                throw ApiException::unprocessable('results.room_not_completed');
            }
            $res = $this->resultRow((int) $room['id'], true);
            if (!$res) {
                throw ApiException::notFound();
            }
            if ($res['status'] !== 'draft') {
                throw ApiException::conflict('results.not_draft');
            }
            $participants = $this->participants($room);
            $norm = ResultValidator::normalize($room, $this->cfg($room), $participants, $this->presentPayload(json_decode($res['payload'], true), $participants));
            $this->db->update('room_results', ['status' => 'published', 'payload' => json_encode($norm, JSON_UNESCAPED_UNICODE), 'published_by' => $a->id, 'published_at' => Clock::db(), 'updated_at' => Clock::db()], 'id = ?', [$res['id']]);
            $this->revision((int) $res['id'], (int) $res['version'], 'publish', 'published', $norm, $a, null);
            $this->scores()?->applyResult($room, $norm, $participants, (int) $res['version'], $a);
            $this->audit->log('results.published', 'room', $room['id'], null, ['version' => (int) $res['version']]);
            return [$room, array_map(fn ($p) => $p['user_id'], $participants)];
        });
        foreach ($userIds as $uid) {
            $this->notifications->notifyUser($uid, 'results_published', ['room' => RoomPresenter::displayName($room)], 'room', $room['public_id']);
        }
        return $this->get($roomPublicId, true);
    }

    /** Correct published results: reverse settlement + scores, store new version with a mandatory reason. */
    public function correct(AuthContext $a, string $roomPublicId, array $payload, string $reason): array
    {
        [$room, $userIds] = $this->db->transaction(function () use ($a, $roomPublicId, $payload, $reason) {
            $room = $this->rooms->getByPublicId($roomPublicId, true);
            $res = $this->resultRow((int) $room['id'], true);
            if (!$res || $res['status'] !== 'published') {
                throw ApiException::unprocessable('results.not_published');
            }
            $participants = $this->participants($room);
            $norm = ResultValidator::normalize($room, $this->cfg($room), $participants, $payload);
            $settlement = $this->activeSettlement((int) $room['id']);
            if ($settlement) {
                $this->container->get(SettlementService::class)->reverseLocked($a, $room, $settlement, $reason);
            }
            $old = json_decode($res['payload'], true);
            $newVersion = (int) $res['version'] + 1;
            $this->scores()?->reverseResult($room, (int) $res['version'], $a, $reason);
            $this->db->update('room_results', ['payload' => json_encode($norm, JSON_UNESCAPED_UNICODE), 'version' => $newVersion, 'edited_by' => $a->id, 'updated_at' => Clock::db()], 'id = ?', [$res['id']]);
            $this->revision((int) $res['id'], $newVersion, 'correct', 'published', $norm, $a, $reason);
            $this->scores()?->applyResult($room, $norm, $participants, $newVersion, $a);
            $this->audit->log('results.corrected', 'room', $room['id'], $old, $norm, ['reason' => $reason, 'version' => $newVersion, 'settlement_reversed' => (bool) $settlement]);
            return [$room, array_map(fn ($p) => $p['user_id'], $participants)];
        });
        foreach ($userIds as $uid) {
            $this->notifications->notifyUser($uid, 'results_corrected', ['room' => RoomPresenter::displayName($room)], 'room', $room['public_id']);
        }
        return $this->get($roomPublicId, true);
    }

    public function history(string $roomPublicId): array
    {
        $room = $this->rooms->getByPublicId($roomPublicId);
        $res = $this->resultRow((int) $room['id']);
        if (!$res) {
            return [];
        }
        $participants = $this->participants($room);
        return array_map(fn ($r) => [
            'version' => (int) $r['version'], 'action' => $r['action'], 'status' => $r['status'],
            'payload' => $this->presentPayload(json_decode($r['payload'], true), $participants),
            'actor_type' => $r['actor_type'], 'actor_id' => (int) $r['actor_id'], 'reason' => $r['reason'], 'created_at' => Clock::iso($r['created_at']),
        ], $this->db->all('SELECT * FROM room_result_revisions WHERE result_id = ? ORDER BY id', [$res['id']]));
    }
}
