<?php

declare(strict_types=1);

namespace App\Modules\Rooms;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Core\Lang;
use App\Core\ValidationException;
use App\Modules\Notifications\NotificationService;
use App\Repositories\RoomRepository;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Paginator;
use App\Support\Uuid;

/**
 * Room configuration and lifecycle: draft -> open -> (full) -> locked -> live -> completed,
 * or cancelled from any non-final state (refund policy applied by RoomRegistrationService).
 */
final class RoomService
{
    public const SLOT_SIZE = ['solo' => 1, 'duo' => 2, 'squad' => 4];
    private const TRANSITIONS = [
        'draft' => ['open', 'cancelled'],
        'open' => ['full', 'locked', 'live', 'cancelled'],
        'full' => ['open', 'locked', 'live', 'cancelled'],
        'locked' => ['live', 'cancelled'],
        'live' => ['completed', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];
    /** Fields editable after the first registration (non-sensitive). */
    public const SAFE_FIELDS = ['description', 'image_file_id'];

    public function __construct(
        private readonly Database $db,
        private readonly RoomRepository $rooms,
        private readonly SettingsService $settings,
        private readonly AuditService $audit,
        private readonly NotificationService $notifications,
        private readonly \App\Modules\Uploads\FileService $files,
    ) {
    }

    // ---- configuration -------------------------------------------------------

    /** Validates a full room configuration and returns DB columns. */
    public function normalizeConfig(array $v, ?array $existing = null): array
    {
        $merged = $existing ? array_merge($this->configFromRow($existing), $v) : $v;
        $gameType = $merged['game_type'];
        $format = $merged['team_format'];
        $slotSize = self::SLOT_SIZE[$format];
        $cap = (int) $merged['player_capacity'];
        $limits = $this->settings->get('rooms.capacity_limits.' . $gameType, ['min' => 2, 'max' => 100]);
        if ($cap < (int) $limits['min'] || $cap > (int) $limits['max'] || $cap % $slotSize !== 0 || intdiv($cap, $slotSize) < 1) {
            throw ValidationException::field('player_capacity', 'rooms.capacity_invalid', ['min' => $limits['min'], 'max' => $limits['max']]);
        }
        $fee = (int) ($merged['entry_fee'] ?? 0);
        $isPaid = $fee > 0;
        $minBps = $this->settings->int('fees.min_platform_fee_bps');
        $maxBps = $this->settings->int('fees.max_platform_fee_bps');
        $bps = $isPaid ? (int) ($merged['platform_fee_bps'] ?? $this->settings->int('fees.default_platform_fee_bps')) : 0;
        if ($isPaid && ($bps < $minBps || $bps > $maxBps)) {
            throw ValidationException::field('platform_fee_bps', 'rooms.platform_fee_out_of_range', ['min' => $minBps / 100, 'max' => $maxBps / 100]);
        }
        $model = $merged['payout_model'] ?? 'none';
        $payout = PayoutConfigValidator::validate($model, $merged['payout_config'] ?? [], $format, $isPaid);
        $refund = PayoutConfigValidator::refundPolicy($merged['refund_policy'] ?? null, (array) $this->settings->get('rooms.default_refund_policy'));

        if (!empty($merged['image_file_id']) && ($merged['image_file_id'] !== ($existing['image_file_id'] ?? null))) {
            $this->files->assertPublicImage($merged['image_file_id']);
        }
        $startMode = $merged['start_mode'] ?? 'manual';
        $startAt = $merged['start_at'] ?? null;
        $deadline = $merged['registration_deadline'] ?? null;
        if ($startMode === 'scheduled') {
            if (!$startAt) {
                throw ValidationException::field('start_at', 'rooms.start_time_required');
            }
            if (!$existing && $startAt <= Clock::db()) {
                throw ValidationException::field('start_at', 'validation.after', ['other' => __('common.now')]);
            }
        }
        if ($deadline && $startAt && $deadline > $startAt) {
            throw ValidationException::field('registration_deadline', 'rooms.deadline_invalid');
        }
        return [
            'kind' => $merged['kind'] ?? 'room',
            'game_type' => $gameType,
            'team_format' => $format,
            'slot_size' => $slotSize,
            'slot_count' => intdiv($cap, $slotSize),
            'player_capacity' => $cap,
            'entry_fee' => $fee,
            'is_paid' => $isPaid ? 1 : 0,
            'platform_fee_bps' => $bps,
            'payout_model' => $model,
            'payout_config' => json_encode($payout, JSON_UNESCAPED_UNICODE),
            'refund_policy' => json_encode($refund),
            'description' => $merged['description'] ?? null,
            'rules' => $merged['rules'] ?? null,
            'image_file_id' => $merged['image_file_id'] ?? null,
            'start_mode' => $startMode,
            'start_at' => $startAt,
            'registration_deadline' => $deadline ?? $startAt,
        ];
    }

    private function configFromRow(array $r): array
    {
        return [
            'kind' => $r['kind'], 'game_type' => $r['game_type'], 'team_format' => $r['team_format'],
            'player_capacity' => (int) $r['player_capacity'], 'entry_fee' => (int) $r['entry_fee'],
            'platform_fee_bps' => (int) $r['platform_fee_bps'], 'payout_model' => $r['payout_model'],
            'payout_config' => json_decode((string) $r['payout_config'], true), 'refund_policy' => json_decode($r['refund_policy'], true),
            'description' => $r['description'], 'rules' => $r['rules'], 'image_file_id' => $r['image_file_id'],
            'start_mode' => $r['start_mode'], 'start_at' => $r['start_at'], 'registration_deadline' => $r['registration_deadline'],
        ];
    }

    /** Atomically allocates a unique two-digit code (10-99) among active rooms. */
    private function insertWithCode(array $cols): int
    {
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $used = array_map('intval', $this->db->column('SELECT display_code FROM rooms WHERE code_active = 1'));
            $free = array_values(array_diff(range(10, 99), $used));
            if (!$free) {
                return 0;
            }
            $code = $free[random_int(0, count($free) - 1)];
            try {
                return $this->db->transaction(fn () => $this->db->insert('rooms', $cols + ['display_code' => $code, 'code_active' => 1]));
            } catch (\PDOException $e) {
                if (!Database::isDuplicateKey($e)) {
                    throw $e;
                }
                // collision with a concurrent creation: retry with another free code
            }
        }
        return 0;
    }

    public function create(AuthContext $actor, array $input, bool $publish): array
    {
        $cols = $this->normalizeConfig($input);
        $now = Clock::db();
        $cols += [
            'public_id' => Uuid::v4(),
            'status' => $publish ? 'open' : 'draft',
            'published_at' => $publish ? $now : null,
            'created_by' => $actor->id,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $roomId = $this->db->transaction(function () use ($cols, $actor, $publish) {
            $id = $this->insertWithCode($cols);
            if ($id === 0) {
                return 0;
            }
            for ($s = 1; $s <= $cols['slot_count']; $s++) {
                for ($seat = 1; $seat <= $cols['slot_size']; $seat++) {
                    $this->db->insert('room_slots', ['room_id' => $id, 'slot_number' => $s, 'seat_number' => $seat, 'updated_at' => Clock::db()]);
                }
            }
            $this->rooms->history($id, null, $cols['status'], $actor->type, $actor->id);
            $this->audit->log('rooms.created', 'room', $id, null, array_diff_key($cols, ['public_id' => 1]));
            return $id;
        });
        if ($roomId === 0) {
            $this->notifications->notifyStaff('rooms.create', 'room_codes_exhausted');
            $this->audit->log('rooms.codes_exhausted', 'room', null);
            throw ApiException::conflict('rooms.codes_exhausted');
        }
        return RoomPresenter::present($this->rooms->find($roomId), true);
    }

    public function update(AuthContext $actor, string $publicId, array $input): array
    {
        return $this->db->transaction(function () use ($actor, $publicId, $input) {
            $room = $this->rooms->getByPublicId($publicId, true);
            $locked = $room['first_registration_at'] !== null || !in_array($room['status'], ['draft', 'open'], true);
            $unsafe = array_diff(array_keys($input), self::SAFE_FIELDS);
            if ($locked && $unsafe) {
                throw ApiException::unprocessable(in_array($room['status'], ['live', 'completed', 'cancelled'], true) ? 'rooms.live_locked' : 'rooms.locked_fields');
            }
            if ($unsafe) {
                $cols = $this->normalizeConfig($input, $room);
                if ((int) $cols['slot_count'] !== (int) $room['slot_count'] || (int) $cols['slot_size'] !== (int) $room['slot_size']) {
                    $this->db->run('DELETE FROM room_slots WHERE room_id = ? AND user_id IS NULL', [$room['id']]);
                    for ($s = 1; $s <= $cols['slot_count']; $s++) {
                        for ($seat = 1; $seat <= $cols['slot_size']; $seat++) {
                            $this->db->insert('room_slots', ['room_id' => $room['id'], 'slot_number' => $s, 'seat_number' => $seat, 'updated_at' => Clock::db()]);
                        }
                    }
                }
            } else {
                $cols = array_intersect_key($input, array_flip(self::SAFE_FIELDS));
                if (!empty($cols['image_file_id'])) {
                    $this->files->assertPublicImage($cols['image_file_id']);
                }
            }
            $cols['updated_by'] = $actor->id;
            $cols['updated_at'] = Clock::db();
            $this->db->update('rooms', $cols, 'id = ?', [$room['id']]);
            $before = array_intersect_key($room, $cols);
            $this->audit->log('rooms.updated', 'room', $room['id'], $before, array_diff_key($cols, ['updated_at' => 1, 'updated_by' => 1]));
            return RoomPresenter::present($this->rooms->find((int) $room['id']), true);
        });
    }

    // ---- lifecycle -------------------------------------------------------------

    /** Conditional atomic transition; returns false if already in/after target (idempotent). */
    public function transition(array $room, string $to, string $actorType, ?int $actorId, ?string $reason = null, array $extra = []): bool
    {
        $from = $room['status'];
        if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw ApiException::unprocessable('rooms.invalid_transition', ['from' => Lang::label('room_status', $from), 'to' => Lang::label('room_status', $to)]);
        }
        $cols = ['status' => $to, 'updated_at' => Clock::db()] + $extra;
        if (in_array($to, (array) $this->settings->get('rooms.release_code_on', ['completed', 'cancelled']), true)) {
            $cols['code_active'] = null; // keep display_code for history, free it for new rooms
        }
        $n = $this->db->update('rooms', $cols, 'id = ? AND status = ?', [$room['id'], $from]);
        if ($n !== 1) {
            return false;
        }
        $this->rooms->history((int) $room['id'], $from, $to, $actorType, $actorId, $reason);
        $this->audit->log('rooms.status_changed', 'room', $room['id'], ['status' => $from], ['status' => $to], ['reason' => $reason], $actorType, $actorId);
        if (in_array($to, ['locked', 'live', 'completed', 'cancelled'], true)) {
            $this->db->run(
                "UPDATE room_invitations SET status = 'expired', pending_flag = NULL, fail_reason = 'expired', decided_at = ? WHERE room_id = ? AND status = 'pending'",
                [Clock::db(), $room['id']]
            );
            $this->db->run("UPDATE room_team_requests SET status = 'closed', open_flag = NULL, closed_at = ? WHERE room_id = ? AND status = 'open'", [Clock::db(), $room['id']]);
        }
        return true;
    }

    public function publish(AuthContext $a, string $publicId): array
    {
        return $this->simpleTransition($a, $publicId, 'open', ['published_at' => Clock::db()]);
    }

    public function lock(AuthContext $a, string $publicId): array
    {
        return $this->simpleTransition($a, $publicId, 'locked', ['locked_at' => Clock::db()]);
    }

    public function complete(AuthContext $a, string $publicId): array
    {
        return $this->simpleTransition($a, $publicId, 'completed', ['completed_at' => Clock::db()]);
    }

    private function simpleTransition(AuthContext $a, string $publicId, string $to, array $extra): array
    {
        $room = $this->db->transaction(function () use ($a, $publicId, $to, $extra) {
            $room = $this->rooms->getByPublicId($publicId, true);
            if ($room['status'] !== $to) {
                $this->transition($room, $to, $a->type, $a->id, null, $extra);
            }
            return $room;
        });
        return RoomPresenter::present($this->rooms->find((int) $room['id']), true);
    }

    /** Start a match (manual or scheduled). Slots are locked from now on. Idempotent. */
    public function start(array|string $roomRef, string $actorType, ?int $actorId, ?string $reason = null): ?array
    {
        $result = $this->db->transaction(function () use ($roomRef, $actorType, $actorId, $reason) {
            $room = is_string($roomRef) ? $this->rooms->getByPublicId($roomRef, true) : $this->rooms->find((int) $roomRef['id'], true);
            if ($room['status'] === 'live') {
                return [$room, false];
            }
            $ok = $this->transition($room, 'live', $actorType, $actorId, $reason, ['started_at' => Clock::db()]);
            return [$room, $ok];
        });
        [$room, $started] = $result;
        if ($started) {
            $name = RoomPresenter::displayName($room);
            foreach ($this->rooms->activeRegistrations((int) $room['id']) as $reg) {
                $this->notifications->notifyUser((int) $reg['user_id'], 'room_started', ['room' => $name], 'room', $room['public_id']);
            }
        }
        return RoomPresenter::present($this->rooms->find((int) $room['id']), true);
    }

    /** Cron: start due scheduled rooms (even if not full) and close registration past deadline. */
    public function runScheduled(): array
    {
        $now = Clock::db();
        $started = 0;
        foreach ($this->db->all("SELECT * FROM rooms WHERE start_mode = 'scheduled' AND status IN ('open','full','locked') AND start_at <= ? ORDER BY start_at LIMIT 200", [$now]) as $room) {
            try {
                $this->start($room, 'system', null, 'scheduled_start');
                $started++;
            } catch (ApiException) {
                // concurrent manual start/cancel: idempotent skip
            }
        }
        $locked = 0;
        foreach ($this->db->all("SELECT * FROM rooms WHERE status IN ('open','full') AND registration_deadline IS NOT NULL AND registration_deadline <= ? LIMIT 200", [$now]) as $room) {
            $locked += $this->db->transaction(function () use ($room) {
                $r = $this->rooms->find((int) $room['id'], true);
                return in_array($r['status'], ['open', 'full'], true) && $this->transition($r, 'locked', 'system', null, 'registration_deadline', ['locked_at' => Clock::db()]) ? 1 : 0;
            });
        }
        return ['started' => $started, 'locked' => $locked];
    }

    // ---- queries ------------------------------------------------------------------

    public function list(array $f, int $page, int $perPage, bool $staff): array
    {
        $where = [];
        $p = [];
        if (!empty($f['status'])) {
            $statuses = array_values(array_intersect(explode(',', $f['status']), array_keys(self::TRANSITIONS)));
            if (!$staff) {
                $statuses = array_values(array_diff($statuses, ['draft']));
            }
            if (!$statuses) {
                $statuses = ['__none__'];
            }
        } else {
            $statuses = $staff ? array_keys(self::TRANSITIONS) : ['open', 'full', 'locked', 'live'];
        }
        $where[] = 'status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
        array_push($p, ...$statuses);
        foreach (['game_type', 'team_format', 'kind'] as $k) {
            if (!empty($f[$k])) {
                $where[] = "$k = ?";
                $p[] = $f[$k];
            }
        }
        if (isset($f['paid']) && $f['paid'] !== null) {
            $where[] = 'is_paid = ?';
            $p[] = $f['paid'] ? 1 : 0;
        }
        if (!empty($f['q'])) {
            if (preg_match('/^\d{2}$/', $f['q'])) {
                $where[] = 'display_code = ?';
                $p[] = (int) $f['q'];
            } else {
                $where[] = 'description LIKE ?';
                $p[] = '%' . addcslashes($f['q'], '%_\\') . '%';
            }
        }
        $order = match ($f['sort'] ?? 'start_at') {
            'newest' => 'id DESC',
            'fee_asc' => 'entry_fee ASC, id DESC',
            'fee_desc' => 'entry_fee DESC, id DESC',
            default => 'start_at IS NULL, start_at ASC, id DESC',
        };
        $w = implode(' AND ', $where);
        return Paginator::paginate($this->db, "SELECT * FROM rooms WHERE $w", "SELECT COUNT(*) FROM rooms WHERE $w", $p, $order, $page, $perPage, fn ($r) => RoomPresenter::present($r, $staff));
    }

    public function detail(string $publicId, ?AuthContext $viewer): array
    {
        $room = $this->rooms->getByPublicId($publicId);
        $staff = $viewer && $viewer->isStaff();
        if ($room['status'] === 'draft' && !$staff) {
            throw ApiException::notFound('rooms.not_found');
        }
        $out = RoomPresenter::present($room, $staff);
        if ($viewer && $viewer->isUser()) {
            $reg = $this->rooms->activeRegistration((int) $room['id'], $viewer->id);
            $seat = $reg ? $this->rooms->seatOf((int) $room['id'], $viewer->id) : null;
            $out['my_registration'] = $reg ? [
                'status' => $reg['status'],
                'status_label' => Lang::label('registration_status', $reg['status']),
                'entry_fee_paid' => (int) $reg['entry_fee_paid'],
                'slot_number' => $seat ? (int) $seat['slot_number'] : null,
                'seat_number' => $seat ? (int) $seat['seat_number'] : null,
                'registered_at' => Clock::iso($reg['registered_at']),
            ] : null;
        }
        return $out;
    }

    public function slots(string $publicId, bool $staff): array
    {
        $room = $this->rooms->getByPublicId($publicId);
        if ($room['status'] === 'draft' && !$staff) {
            throw ApiException::notFound('rooms.not_found');
        }
        $rows = $this->db->all(
            'SELECT s.slot_number, s.seat_number, s.user_id, u.public_id, u.display_name, u.avatar, u.avatar_frame, u.score, rr.team_id
             FROM room_slots s LEFT JOIN users u ON u.id = s.user_id LEFT JOIN room_registrations rr ON rr.id = s.registration_id
             WHERE s.room_id = ? ORDER BY s.slot_number, s.seat_number',
            [$room['id']]
        );
        $teamIds = array_filter(array_unique(array_map(fn ($r) => $r['team_id'], $rows)));
        $teams = [];
        if ($teamIds) {
            foreach ($this->db->all('SELECT id, public_id, name FROM teams WHERE id IN (' . implode(',', array_map('intval', $teamIds)) . ')') as $t) {
                $teams[(int) $t['id']] = ['id' => $t['public_id'], 'name' => $t['name']];
            }
        }
        $slots = [];
        foreach ($rows as $r) {
            $n = (int) $r['slot_number'];
            $slots[$n] ??= ['slot_number' => $n, 'seats' => []];
            $slots[$n]['seats'][] = [
                'seat_number' => (int) $r['seat_number'],
                'occupied' => $r['user_id'] !== null,
                'player' => $r['user_id'] ? ['id' => $r['public_id'], 'display_name' => $r['display_name'], 'avatar' => $r['avatar'], 'avatar_frame' => \App\Modules\Users\AvatarFrames::forRow($r)] : null,
                'registered_with_team' => $r['team_id'] ? ($teams[(int) $r['team_id']] ?? null) : null,
            ];
        }
        return ['room_id' => $room['public_id'], 'movement_locked' => in_array($room['status'], ['live', 'completed', 'cancelled'], true), 'slots' => array_values($slots)];
    }

    public function myActiveRooms(int $userId): array
    {
        $rows = $this->db->all(
            "SELECT r.* FROM rooms r JOIN room_registrations rr ON rr.room_id = r.id
             WHERE rr.user_id = ? AND rr.status = 'registered' AND r.status IN ('open','full','locked','live') ORDER BY r.start_at IS NULL, r.start_at",
            [$userId]
        );
        return array_map(fn ($r) => RoomPresenter::present($r), $rows);
    }

    public function participants(string $publicId): array
    {
        $room = $this->rooms->getByPublicId($publicId);
        $rows = $this->db->all(
            "SELECT rr.*, u.public_id upid, u.display_name, u.codm_uid, u.codm_username, s.slot_number, s.seat_number, t.public_id tpid, t.name tname
             FROM room_registrations rr JOIN users u ON u.id = rr.user_id
             LEFT JOIN room_slots s ON s.registration_id = rr.id
             LEFT JOIN teams t ON t.id = rr.team_id
             WHERE rr.room_id = ? ORDER BY rr.id",
            [$room['id']]
        );
        return array_map(fn ($r) => [
            'registration_id' => (int) $r['id'],
            'user' => ['id' => $r['upid'], 'display_name' => $r['display_name'], 'codm_uid' => $r['codm_uid'], 'codm_username' => $r['codm_username']],
            'team' => $r['tpid'] ? ['id' => $r['tpid'], 'name' => $r['tname']] : null,
            'source' => $r['source'],
            'status' => $r['status'],
            'slot_number' => $r['slot_number'] !== null ? (int) $r['slot_number'] : null,
            'seat_number' => $r['seat_number'] !== null ? (int) $r['seat_number'] : null,
            'entry_fee_paid' => (int) $r['entry_fee_paid'],
            'refunded_amount' => (int) $r['refunded_amount'],
            'absent' => (bool) $r['absent'],
            'registered_at' => Clock::iso($r['registered_at']),
        ], $rows);
    }
}
