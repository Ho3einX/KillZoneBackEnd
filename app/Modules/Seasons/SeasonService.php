<?php

declare(strict_types=1);

namespace App\Modules\Seasons;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Database;
use App\Services\AuditService;
use App\Services\SettingsService;
use App\Support\Paginator;
use App\Support\Uuid;

/**
 * Seasons (default 30 days). Rollover is atomic and idempotent:
 *  - the active season row is locked;
 *  - a season_rollovers row with UNIQUE(from_season_id) is inserted first, so a
 *    concurrent manual + cron trigger can only succeed once;
 *  - the leaderboard/ranks/scores are archived, then every score becomes floor(score / 2).
 */
final class SeasonService
{
    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly AuditService $audit,
    ) {
    }

    public function active(bool $forUpdate = false): array
    {
        $s = $this->db->one("SELECT * FROM seasons WHERE status = 'active'" . ($forUpdate ? ' FOR UPDATE' : ''));
        if ($s) {
            return $s;
        }
        // Self-heal: create the first season.
        $num = (int) $this->db->value('SELECT COALESCE(MAX(number), 0) FROM seasons') + 1;
        $len = max(1, $this->settings->int('seasons.length_days'));
        try {
            $this->db->insert('seasons', ['number' => $num, 'name' => __('seasons.season_name', ['number' => $num]), 'starts_at' => Clock::db(), 'ends_at' => Clock::dbOffset("+{$len} days"), 'status' => 'active', 'active_flag' => 1, 'created_at' => Clock::db()]);
        } catch (\PDOException $e) {
            if (!Database::isDuplicateKey($e)) {
                throw $e;
            }
        }
        return $this->db->one("SELECT * FROM seasons WHERE status = 'active'" . ($forUpdate ? ' FOR UPDATE' : ''));
    }

    public static function present(array $s): array
    {
        return [
            'id' => (int) $s['id'],
            'number' => (int) $s['number'],
            'name' => $s['name'],
            'status' => $s['status'],
            'starts_at' => Clock::iso($s['starts_at']),
            'ends_at' => Clock::iso($s['ends_at']),
            'archived_at' => Clock::iso($s['archived_at']),
        ];
    }

    public function current(): array
    {
        $s = $this->active();
        return self::present($s) + [
            'seconds_remaining' => max(0, Clock::ts($s['ends_at']) - Clock::now()->getTimestamp()),
            'length_days' => $this->settings->int('seasons.length_days'),
            'auto_rollover' => $this->settings->bool('seasons.auto_rollover'),
            'rollover_rule' => 'floor(score / 2)',
        ];
    }

    public function archive(int $page, int $perPage): array
    {
        return Paginator::paginate($this->db, "SELECT * FROM seasons WHERE status = 'archived'", "SELECT COUNT(*) FROM seasons WHERE status = 'archived'", [], 'number DESC', $page, $perPage, [self::class, 'present']);
    }

    public function archivedLeaderboard(int $seasonId, ?int $tierId, int $page, int $perPage): array
    {
        $s = $this->db->one('SELECT * FROM seasons WHERE id = ?', [$seasonId]) ?? throw ApiException::notFound();
        $w = 'a.season_id = ?' . ($tierId ? ' AND a.rank_tier_id = ?' : '');
        $p = $tierId ? [$seasonId, $tierId] : [$seasonId];
        $data = Paginator::paginate(
            $this->db,
            "SELECT a.*, u.public_id, u.display_name, u.avatar, u.avatar_frame, u.score u_score FROM season_archives a JOIN users u ON u.id = a.user_id WHERE $w",
            "SELECT COUNT(*) FROM season_archives a WHERE $w",
            $p,
            'a.rank_tier_id IS NULL, a.score DESC, a.position_in_rank ASC',
            $page,
            $perPage,
            fn ($r) => ['id' => $r['public_id'], 'display_name' => $r['display_name'], 'avatar' => $r['avatar'], 'avatar_frame' => \App\Modules\Users\AvatarFrames::effective($r['avatar_frame'], (int) $r['u_score']), 'score' => (int) $r['score'], 'rank_name' => $r['rank_name'], 'position_in_rank' => $r['position_in_rank'] !== null ? (int) $r['position_in_rank'] : null]
        );
        return ['season' => self::present($s)] + $data;
    }

    /** @param 'manual'|'cron' $trigger */
    public function rollover(string $trigger, ?int $actorId, ?int $expectedSeasonId = null): array
    {
        // The season this trigger intends to close. Concurrent triggers all capture the same id;
        // after the first one commits, the others see a different active season and stop.
        $expected = $expectedSeasonId ?? (int) $this->active()['id'];
        $result = $this->db->transaction(function () use ($trigger, $actorId, $expected) {
            $season = $this->active(true);
            if ((int) $season['id'] !== $expected) {
                throw ApiException::conflict('seasons.rollover_in_progress');
            }
            if ($trigger === 'cron' && Clock::ts($season['ends_at']) > Clock::now()->getTimestamp()) {
                return null;
            }
            try {
                $rid = $this->db->insert('season_rollovers', [
                    'public_id' => Uuid::v4(), 'from_season_id' => $season['id'], 'trigger' => $trigger,
                    'actor_id' => $actorId, 'created_at' => Clock::db(),
                ]);
            } catch (\PDOException $e) {
                if (Database::isDuplicateKey($e)) {
                    throw ApiException::conflict('seasons.rollover_in_progress');
                }
                throw $e;
            }
            $now = Clock::db();
            // 1) archive leaderboard snapshot (rank + position within rank) for every user with a score
            $this->db->run(
                "INSERT INTO season_archives (season_id, user_id, score, rank_tier_id, rank_name, position_in_rank, score_achieved_at, created_at)
                 SELECT ?, x.id, x.score, x.tier_id, x.tier_name,
                        ROW_NUMBER() OVER (PARTITION BY x.tier_id ORDER BY x.score DESC, x.score_achieved_at ASC, x.id ASC),
                        x.score_achieved_at, ?
                 FROM (
                    SELECT u.id, u.score, u.score_achieved_at, t.id tier_id, t.name tier_name
                    FROM users u LEFT JOIN rank_tiers t ON u.score >= t.min_score AND (t.max_score IS NULL OR u.score < t.max_score)
                    WHERE u.score > 0
                 ) x",
                [$season['id'], $now]
            );
            // 2) close the season and open the next one
            $len = max(1, $this->settings->int('seasons.length_days'));
            $this->db->update('seasons', ['status' => 'archived', 'active_flag' => null, 'archived_at' => $now], 'id = ?', [$season['id']]);
            $num = (int) $season['number'] + 1;
            $newId = $this->db->insert('seasons', [
                'number' => $num, 'name' => __('seasons.season_name', ['number' => $num]),
                'starts_at' => $now, 'ends_at' => Clock::dbOffset("+{$len} days"),
                'status' => 'active', 'active_flag' => 1, 'created_at' => $now,
            ]);
            // 3) record old/new score for each changed user, then halve (floor)
            $this->db->run(
                "INSERT INTO score_history (user_id, season_id, previous_score, delta, new_score, reason, source, rollover_id, admin_id, created_at)
                 SELECT id, ?, score, CAST(FLOOR(score / 2) AS SIGNED) - CAST(score AS SIGNED), FLOOR(score / 2), 'season_rollover', 'rollover', ?, ?, ?
                 FROM users WHERE score > 0",
                [$newId, $rid, $actorId, $now]
            );
            $affected = $this->db->run('UPDATE users SET score = FLOOR(score / 2) WHERE score > 0')->rowCount();
            $this->db->update('season_rollovers', ['to_season_id' => $newId, 'users_affected' => $affected], 'id = ?', [$rid]);
            $this->audit->log('seasons.rolled_over', 'season', $season['id'], ['season' => (int) $season['number']], ['season' => $num, 'users_affected' => $affected], ['trigger' => $trigger], $actorId ? 'owner' : 'system', $actorId);
            return ['rollover_id' => $this->db->value('SELECT public_id FROM season_rollovers WHERE id = ?', [$rid]), 'from_season' => (int) $season['number'], 'to_season' => $num, 'users_affected' => $affected];
        });
        if ($result === null) {
            throw ApiException::unprocessable('seasons.not_due');
        }
        return $result;
    }

    /** Cron task: automatic rollover when the active season has ended. */
    public function runScheduled(): array
    {
        if (!$this->settings->bool('seasons.auto_rollover') || !$this->settings->moduleEnabled('seasons')) {
            return ['rolled_over' => false];
        }
        try {
            return ['rolled_over' => true] + $this->rollover('cron', null);
        } catch (ApiException) {
            return ['rolled_over' => false];
        }
    }

    public function updateConfig(int $lengthDays, bool $autoRollover, bool $applyToCurrent): array
    {
        $this->settings->setGroup('seasons', ['length_days' => $lengthDays, 'auto_rollover' => $autoRollover]);
        if ($applyToCurrent) {
            $s = $this->active();
            $this->db->update('seasons', ['ends_at' => \App\Core\Clock::db((new \DateTimeImmutable($s['starts_at'], new \DateTimeZone('UTC')))->modify("+{$lengthDays} days"))], 'id = ?', [$s['id']]);
        }
        $this->audit->log('owner.season_config_updated', 'season', null, null, ['length_days' => $lengthDays, 'auto_rollover' => $autoRollover, 'apply_to_current' => $applyToCurrent]);
        return $this->current();
    }
}
