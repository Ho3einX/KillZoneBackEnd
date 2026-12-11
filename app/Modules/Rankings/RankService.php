<?php

declare(strict_types=1);

namespace App\Modules\Rankings;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Database;
use App\Core\ValidationException;
use App\Modules\Users\UserPresenter;
use App\Services\AuditService;
use App\Services\SettingsService;

/**
 * Rank tiers use half-open ranges [min_score, max_score). Tiers must start at 0,
 * be contiguous and end with an unbounded tier, so every score belongs to exactly
 * one tier. Ranks are derived from the current score (never stored), so a tier
 * change re-ranks everyone immediately; archived seasons keep their snapshot.
 * Leaderboard order: score DESC, earlier achievement (score_achieved_at) ASC, user id ASC.
 */
final class RankService
{
    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly AuditService $audit,
    ) {
    }

    public function tiers(): array
    {
        return $this->db->all('SELECT * FROM rank_tiers ORDER BY min_score');
    }

    public static function presentTier(?array $t): ?array
    {
        if (!$t) {
            return null;
        }
        return [
            'id' => (int) $t['id'],
            'name' => $t['name'],
            'icon_file_id' => $t['icon_file_id'],
            'order' => (int) $t['sort_order'],
            'min_score' => (int) $t['min_score'],
            'max_score' => $t['max_score'] !== null ? (int) $t['max_score'] : null,
            'leaderboard_size' => (int) $t['leaderboard_size'],
        ];
    }

    public function tierFor(int $score): ?array
    {
        return $this->db->one('SELECT * FROM rank_tiers WHERE min_score <= ? AND (max_score IS NULL OR max_score > ?) ORDER BY min_score DESC LIMIT 1', [$score, $score]);
    }

    /** Validate a complete tier configuration. @return list<array> normalized */
    public static function validateTiers(array $tiers): array
    {
        $fail = fn (string $d) => throw ValidationException::field('tiers', 'rankings.tiers_invalid', ['detail' => $d]);
        if (!$tiers || !array_is_list($tiers) || count($tiers) > 50) {
            $fail('1..50');
        }
        $norm = [];
        foreach ($tiers as $t) {
            if (!is_array($t) || !isset($t['name'], $t['min_score']) || !is_string($t['name']) || trim($t['name']) === '' || mb_strlen($t['name']) > 64) {
                $fail('name');
            }
            if (!is_int($t['min_score']) || $t['min_score'] < 0 || (isset($t['max_score']) && (!is_int($t['max_score']) || $t['max_score'] <= $t['min_score']))) {
                $fail('min_score < max_score');
            }
            $size = $t['leaderboard_size'] ?? 30;
            if (!is_int($size) || $size < 1 || $size > 500) {
                $fail('leaderboard_size 1..500');
            }
            $norm[] = ['name' => trim($t['name']), 'min_score' => $t['min_score'], 'max_score' => $t['max_score'] ?? null, 'leaderboard_size' => $size, 'icon_file_id' => $t['icon_file_id'] ?? null];
        }
        usort($norm, fn ($a, $b) => $a['min_score'] <=> $b['min_score']);
        if ($norm[0]['min_score'] !== 0) {
            $fail('first tier must start at 0');
        }
        $names = [];
        foreach ($norm as $i => $t) {
            if (isset($names[$t['name']])) {
                $fail('duplicate name');
            }
            $names[$t['name']] = true;
            $last = $i === count($norm) - 1;
            if (!$last && $t['max_score'] === null) {
                $fail('only the last tier may be unbounded');
            }
            if (!$last && $norm[$i + 1]['min_score'] !== $t['max_score']) {
                $fail('tiers must be contiguous without gaps or overlaps');
            }
            if ($last && $t['max_score'] !== null) {
                $fail('the last tier must be unbounded');
            }
        }
        return $norm;
    }

    public function replaceTiers(array $tiers): array
    {
        $norm = self::validateTiers($tiers);
        return $this->db->transaction(function () use ($norm) {
            $before = array_map([self::class, 'presentTier'], $this->tiers());
            $this->db->run('DELETE FROM rank_tiers');
            $now = Clock::db();
            foreach ($norm as $i => $t) {
                $this->db->insert('rank_tiers', $t + ['sort_order' => $i + 1, 'created_at' => $now, 'updated_at' => $now]);
            }
            $after = array_map([self::class, 'presentTier'], $this->tiers());
            \App\Modules\Users\AvatarFrames::reset();
            $this->audit->log('owner.rank_tiers_updated', 'rank_tiers', null, ['tiers' => $before], ['tiers' => $after]);
            return $after;
        });
    }

    public function leaderboard(int $tierId, ?int $limit = null): array
    {
        $t = $this->db->one('SELECT * FROM rank_tiers WHERE id = ?', [$tierId]) ?? throw ApiException::notFound('rankings.tier_not_found');
        $size = min((int) $t['leaderboard_size'], $limit ?? PHP_INT_MAX);
        $rows = $this->db->all(
            "SELECT * FROM users WHERE status <> 'banned' AND score >= ? " . ($t['max_score'] !== null ? 'AND score < ? ' : '') .
            'ORDER BY score DESC, score_achieved_at ASC, id ASC LIMIT ' . (int) $size,
            $t['max_score'] !== null ? [(int) $t['min_score'], (int) $t['max_score']] : [(int) $t['min_score']]
        );
        $defaults = (array) $this->settings->get('privacy.defaults', []);
        $items = [];
        foreach ($rows as $i => $u) {
            $privacy = UserPresenter::privacy($u, $defaults);
            $items[] = UserPresenter::brief($u) + ['position' => $i + 1, 'score' => !empty($privacy['show_score']) ? (int) $u['score'] : null];
        }
        return ['tier' => self::presentTier($t), 'items' => $items];
    }

    public function myRank(array $user): array
    {
        $score = (int) $user['score'];
        $t = $this->tierFor($score);
        $position = null;
        if ($t) {
            $position = 1 + (int) $this->db->value(
                "SELECT COUNT(*) FROM users WHERE status <> 'banned' AND score >= ? " . ($t['max_score'] !== null ? 'AND score < ? ' : '') .
                'AND (score > ? OR (score = ? AND (score_achieved_at < ? OR (score_achieved_at = ? AND id < ?))))',
                array_merge([(int) $t['min_score']], $t['max_score'] !== null ? [(int) $t['max_score']] : [], [$score, $score, $user['score_achieved_at'], $user['score_achieved_at'], (int) $user['id']])
            );
        }
        $next = $t && $t['max_score'] !== null ? $this->tierFor((int) $t['max_score']) : null;
        return [
            'score' => $score,
            'tier' => self::presentTier($t),
            'position_in_tier' => $position,
            'next_tier' => self::presentTier($next),
            'points_to_next_tier' => $next ? (int) $next['min_score'] - $score : null,
        ];
    }

    /** Top players across tiers for the home dashboard (highest tiers first). */
    public function topPlayers(int $perTier): array
    {
        $out = [];
        foreach (array_reverse($this->tiers()) as $t) {
            $lb = $this->leaderboard((int) $t['id'], $perTier);
            if ($lb['items']) {
                $out[] = $lb;
            }
        }
        return $out;
    }
}
