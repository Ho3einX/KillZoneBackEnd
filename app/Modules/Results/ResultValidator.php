<?php

declare(strict_types=1);

namespace App\Modules\Results;

use App\Core\ApiException;
use App\Core\ValidationException;

/**
 * Validates an admin-entered result payload against the room's payout model
 * and its actual participants. Users are referenced by public id; slots by
 * team-slot number. Any "assist" field is rejected: Assists are never recorded.
 *
 * Payload keys:
 *  mode: team | individual | kill | none (defaults from payout model)
 *  placements: [{place, slot_number}]                   (team)
 *  team_members_custom: [{slot_number, members:[{user_id, amount}]}] (team, member_split=custom)
 *  awards: [{code, user_id}]                             (team; only configured codes)
 *  team_score_deltas: [{slot_number, score_delta}]       (team)
 *  players: [{user_id, kills?, prize?, score_delta?}]    (individual / kill / score-only)
 *  winners: [{rank, user_id}] | [{rank, slot_number, members?:[{user_id, amount}]}] (kill rank awards)
 */
final class ResultValidator
{
    private const KEYS = ['mode', 'placements', 'team_members_custom', 'awards', 'team_score_deltas', 'players', 'winners', 'note'];

    /** @param array<string, array> $participants keyed by user public id: [user_id, slot_number, absent, fee, public_id] */
    public static function normalize(array $room, array $cfg, array $participants, array $payload): array
    {
        self::rejectAssists($payload);
        foreach (array_keys($payload) as $k) {
            if (!in_array($k, self::KEYS, true)) {
                throw new ValidationException([(string) $k => [__('validation.unknown_field', ['field' => (string) $k])]]);
            }
        }
        $default = match ($room['payout_model']) {
            'team_placement' => 'team',
            'individual' => 'individual',
            'kill_based' => 'kill',
            default => 'none',
        };
        $mode = $payload['mode'] ?? $default;
        $slotsInPlay = array_values(array_unique(array_map(fn ($p) => $p['slot_number'], $participants)));
        $allowed = [$default];
        if ($room['payout_model'] === 'team_placement' && !empty($cfg['allow_individual_when_small']) && count($slotsInPlay) <= 3) {
            $allowed[] = 'individual';
        }
        if (!in_array($mode, $allowed, true)) {
            if ($mode === 'individual') {
                throw ApiException::unprocessable('results.too_many_teams_for_individual');
            }
            throw ValidationException::field('mode', 'validation.in');
        }
        if ($mode === 'individual' && count($slotsInPlay) > 3) {
            throw ApiException::unprocessable('results.too_many_teams_for_individual');
        }

        $uid = function (mixed $publicId) use ($participants): int {
            if (!is_string($publicId) || !isset($participants[$publicId])) {
                throw ApiException::unprocessable('results.invalid_participant', ['user' => is_scalar($publicId) ? (string) $publicId : '?']);
            }
            return $participants[$publicId]['user_id'];
        };
        $slot = function (mixed $n) use ($slotsInPlay): int {
            if (!is_int($n) || !in_array($n, $slotsInPlay, true)) {
                throw ApiException::unprocessable('results.invalid_slot', ['slot' => is_scalar($n) ? (string) $n : '?']);
            }
            return $n;
        };
        $nonNeg = function (mixed $v, string $field): int {
            if (!is_int($v) || $v < 0) {
                throw ValidationException::field($field, 'validation.min', ['min' => 0]);
            }
            return $v;
        };
        $delta = function (mixed $v): int {
            if (!is_int($v) || $v < -100000 || $v > 100000) {
                throw ValidationException::field('score_delta', 'validation.integer');
            }
            return $v;
        };

        $out = ['mode' => $mode, 'placements' => [], 'team_members_custom' => [], 'awards' => [], 'team_score_deltas' => [], 'players' => [], 'winners' => [], 'note' => isset($payload['note']) ? mb_substr((string) $payload['note'], 0, 1000) : null];

        if ($mode === 'team') {
            $seenPlace = [];
            $seenSlot = [];
            foreach ((array) ($payload['placements'] ?? []) as $p) {
                $place = $nonNeg($p['place'] ?? null, 'placements');
                $s = $slot($p['slot_number'] ?? null);
                if ($place < 1 || isset($seenPlace[$place]) || isset($seenSlot[$s])) {
                    throw ApiException::unprocessable('results.duplicate_placement');
                }
                $seenPlace[$place] = $seenSlot[$s] = true;
                $out['placements'][] = ['place' => $place, 'slot_number' => $s];
            }
            usort($out['placements'], fn ($a, $b) => $a['place'] <=> $b['place']);
            foreach ((array) ($payload['team_members_custom'] ?? []) as $tm) {
                $s = $slot($tm['slot_number'] ?? null);
                $members = [];
                foreach ((array) ($tm['members'] ?? []) as $m) {
                    $u = $uid($m['user_id'] ?? null);
                    if ($participants[$m['user_id']]['slot_number'] !== $s) {
                        throw ApiException::unprocessable('results.invalid_participant', ['user' => (string) $m['user_id']]);
                    }
                    $members[] = ['user_id' => $u, 'amount' => $nonNeg($m['amount'] ?? null, 'amount')];
                }
                $out['team_members_custom'][$s] = $members;
            }
            $codes = array_column($cfg['awards'] ?? [], 'code');
            foreach ((array) ($payload['awards'] ?? []) as $a) {
                if (!in_array($a['code'] ?? null, $codes, true)) {
                    throw ValidationException::field('awards', 'validation.in');
                }
                $out['awards'][] = ['code' => $a['code'], 'user_id' => $uid($a['user_id'] ?? null)];
            }
        }
        // Team-result score changes (per team slot; in solo rooms a slot is one player).
        if ($mode !== 'individual') {
            foreach ((array) ($payload['team_score_deltas'] ?? []) as $d) {
                $out['team_score_deltas'][] = ['slot_number' => $slot($d['slot_number'] ?? null), 'score_delta' => $delta($d['score_delta'] ?? null)];
            }
        } elseif (!empty($payload['team_score_deltas'])) {
            throw ValidationException::field('team_score_deltas', 'validation.unknown_field');
        }

        foreach ((array) ($payload['players'] ?? []) as $p) {
            $u = $uid($p['user_id'] ?? null);
            $row = ['user_id' => $u];
            if ($mode === 'kill') {
                $row['kills'] = $nonNeg($p['kills'] ?? 0, 'kills');
            } elseif (array_key_exists('kills', $p)) {
                throw ValidationException::field('kills', 'validation.unknown_field');
            }
            if ($mode === 'individual') {
                $row['prize'] = $nonNeg($p['prize'] ?? 0, 'prize');
            } elseif (array_key_exists('prize', $p)) {
                throw ValidationException::field('prize', 'validation.unknown_field');
            }
            if (array_key_exists('score_delta', $p)) {
                if ($mode !== 'individual') {
                    // Independent per-player score changes are only for small rooms (<= 3 teams).
                    if (count($slotsInPlay) > 3) {
                        throw ApiException::unprocessable('results.too_many_teams_for_individual');
                    }
                }
                $row['score_delta'] = $delta($p['score_delta']);
            }
            $out['players'][$u] = $row;
        }
        $out['players'] = array_values($out['players']);

        if ($mode === 'kill') {
            $sel = $cfg['winner_selection'] ?? 'none';
            foreach ((array) ($payload['winners'] ?? []) as $w) {
                $rank = $nonNeg($w['rank'] ?? null, 'winners');
                if ($sel === 'top3_players') {
                    $out['winners'][] = ['rank' => $rank, 'user_id' => $uid($w['user_id'] ?? null)];
                } elseif ($sel === 'top3_teams') {
                    $s = $slot($w['slot_number'] ?? null);
                    $members = null;
                    if (($cfg['team_award_split'] ?? null) === 'custom') {
                        if (!isset($w['members'])) {
                            throw ApiException::unprocessable('results.winner_rule_missing');
                        }
                        $members = [];
                        foreach ((array) $w['members'] as $m) {
                            $members[] = ['user_id' => $uid($m['user_id'] ?? null), 'amount' => $nonNeg($m['amount'] ?? null, 'amount')];
                        }
                    }
                    $out['winners'][] = ['rank' => $rank, 'slot_number' => $s, 'members' => $members];
                } else {
                    throw ValidationException::field('winners', 'validation.unknown_field');
                }
            }
            $ranks = array_column($out['winners'], 'rank');
            if (count($ranks) !== count(array_unique($ranks))) {
                throw ApiException::unprocessable('results.duplicate_placement');
            }
        }
        return $out;
    }

    private static function rejectAssists(mixed $data): void
    {
        if (!is_array($data)) {
            return;
        }
        foreach ($data as $k => $v) {
            if (is_string($k) && stripos($k, 'assist') !== false) {
                throw new ApiException('results.assists_not_supported', 422, [], [], 'assists_not_supported');
            }
            self::rejectAssists($v);
        }
    }
}
