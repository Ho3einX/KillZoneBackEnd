<?php

declare(strict_types=1);

namespace App\Modules\Rankings;

use App\Core\ApiException;
use App\Core\AuthContext;
use App\Core\Clock;
use App\Core\Database;
use App\Services\AuditService;
use App\Support\Paginator;

/**
 * Admin-assigned performance score ("Win Rate" in the UI). Never derived from
 * kills, assists or match counts. Every change is an immutable history row:
 * previous, delta, new, reason, room, admin, season, timestamp. Scores floor at 0.
 */
final class ScoreService
{
    public function __construct(private readonly Database $db, private readonly AuditService $audit)
    {
    }

    public function currentSeasonId(): ?int
    {
        $id = $this->db->value("SELECT id FROM seasons WHERE status = 'active' LIMIT 1");
        return $id ? (int) $id : null;
    }

    /** Apply one delta (caller may be inside a transaction). Returns the history row id. */
    public function change(int $userId, int $delta, string $source, ?string $reason, ?int $adminId, ?int $roomId = null, ?int $version = null): int
    {
        return $this->db->transaction(function () use ($userId, $delta, $source, $reason, $adminId, $roomId, $version) {
            $u = $this->db->one('SELECT id, score FROM users WHERE id = ? FOR UPDATE', [$userId]) ?? throw ApiException::notFound();
            $prev = (int) $u['score'];
            $new = max(0, $prev + $delta);
            if ($new !== $prev) {
                $this->db->update('users', ['score' => $new, 'score_achieved_at' => Clock::db(), 'updated_at' => Clock::db()], 'id = ?', [$userId]);
            }
            return $this->db->insert('score_history', [
                'user_id' => $userId,
                'season_id' => $this->currentSeasonId(),
                'previous_score' => $prev,
                'delta' => $new - $prev,
                'new_score' => $new,
                'reason' => $reason,
                'source' => $source,
                'room_id' => $roomId,
                'result_version' => $version,
                'admin_id' => $adminId,
                'created_at' => Clock::db(),
            ]);
        });
    }

    /**
     * Apply score changes from a published result. Team rooms: the admin's per-team
     * delta applies to each registered, non-absent member of that team slot; in
     * rooms with <= 3 teams a per-player delta overrides it (independent values).
     */
    public function applyResult(array $room, array $norm, array $participants, int $version, AuthContext $a): void
    {
        $deltas = [];
        foreach ($norm['team_score_deltas'] ?? [] as $d) {
            foreach ($participants as $p) {
                if ($p['slot_number'] === $d['slot_number'] && !$p['absent']) {
                    $deltas[$p['user_id']] = $d['score_delta'];
                }
            }
        }
        foreach ($norm['players'] ?? [] as $p) {
            if (array_key_exists('score_delta', $p)) {
                $deltas[$p['user_id']] = $p['score_delta'];
            }
        }
        ksort($deltas); // deterministic lock order
        foreach ($deltas as $uid => $delta) {
            if ($delta !== 0) {
                $this->change($uid, $delta, 'result', 'room_result', $a->id, (int) $room['id'], $version);
            }
        }
        if ($deltas) {
            $this->audit->log('scores.result_applied', 'room', $room['id'], null, ['version' => $version, 'deltas' => $deltas]);
        }
    }

    /** Compensate the score changes of a result version (correction workflow). */
    public function reverseResult(array $room, int $version, AuthContext $a, string $reason): void
    {
        $rows = $this->db->all("SELECT user_id, SUM(delta) d FROM score_history WHERE room_id = ? AND result_version = ? AND source IN ('result','result_reversal') GROUP BY user_id ORDER BY user_id", [$room['id'], $version]);
        foreach ($rows as $r) {
            if ((int) $r['d'] !== 0) {
                $this->change((int) $r['user_id'], -(int) $r['d'], 'result_reversal', $reason, $a->id, (int) $room['id'], $version);
            }
        }
    }

    public function manual(AuthContext $a, int $userId, int $delta, string $reason): array
    {
        $id = $this->change($userId, $delta, 'manual', $reason, $a->id);
        $this->audit->log('scores.manual_adjustment', 'user', $userId, null, ['delta' => $delta, 'history_id' => $id], ['reason' => $reason]);
        return self::present($this->db->one('SELECT * FROM score_history WHERE id = ?', [$id]));
    }

    public static function present(array $h): array
    {
        return [
            'id' => (int) $h['id'],
            'season_id' => $h['season_id'] !== null ? (int) $h['season_id'] : null,
            'previous_score' => (int) $h['previous_score'],
            'delta' => (int) $h['delta'],
            'new_score' => (int) $h['new_score'],
            'reason' => $h['reason'],
            'source' => $h['source'],
            'room_id' => $h['room_public_id'] ?? null,
            'created_at' => Clock::iso($h['created_at']),
        ];
    }

    public function history(int $userId, int $page, int $perPage): array
    {
        return Paginator::paginate(
            $this->db,
            'SELECT h.*, r.public_id room_public_id FROM score_history h LEFT JOIN rooms r ON r.id = h.room_id WHERE h.user_id = ?',
            'SELECT COUNT(*) FROM score_history h WHERE h.user_id = ?',
            [$userId],
            'h.id DESC',
            $page,
            $perPage,
            [self::class, 'present']
        );
    }
}
