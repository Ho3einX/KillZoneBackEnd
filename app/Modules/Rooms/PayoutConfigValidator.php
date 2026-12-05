<?php

declare(strict_types=1);

namespace App\Modules\Rooms;

use App\Core\ValidationException;

/**
 * Validates and normalizes per-room payout configuration. Models are explicit
 * and mutually exclusive: team_placement, individual, kill_based, none.
 * Assists are never accepted anywhere.
 *
 * Shares: each row uses exactly one of "bps" (basis points of the distributable
 * pool; 10000 = 100%) or "amount" (fixed integer in the smallest currency unit).
 */
final class PayoutConfigValidator
{
    private const COMMON = ['remainder_policy', 'sponsor_amount'];

    public static function fail(string $detailKey, array $p = []): never
    {
        throw ValidationException::field('payout_config', 'rooms.payout_invalid', ['detail' => __('rooms.payout_detail.' . $detailKey, $p)]);
    }

    private static function allowKeys(array $cfg, array $allowed): void
    {
        foreach (array_keys($cfg) as $k) {
            if (stripos((string) $k, 'assist') !== false) {
                throw ValidationException::field('payout_config', 'results.assists_not_supported');
            }
            if (!in_array($k, $allowed, true)) {
                self::fail('unknown_key', ['key' => (string) $k]);
            }
        }
    }

    private static function int(mixed $v, string $key, int $min = 0, ?int $max = null): int
    {
        if (!is_int($v) && !(is_string($v) && preg_match('/^\d{1,15}$/', $v))) {
            self::fail('invalid_value', ['key' => $key]);
        }
        $v = (int) $v;
        if ($v < $min || ($max !== null && $v > $max)) {
            self::fail('invalid_value', ['key' => $key]);
        }
        return $v;
    }

    /** @return array{0:array,1:int} normalized rows and their total bps */
    private static function shareRows(mixed $rows, string $indexKey, string $label): array
    {
        if (!is_array($rows) || !array_is_list($rows) || !$rows) {
            self::fail('rank_awards_required');
        }
        $out = [];
        $bps = 0;
        $expected = 1;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                self::fail('invalid_value', ['key' => $label]);
            }
            self::allowKeys($row, [$indexKey, 'bps', 'amount']);
            $idx = self::int($row[$indexKey] ?? null, $indexKey, 1, 1000);
            if ($idx !== $expected) {
                self::fail('placement_sequence');
            }
            $expected++;
            $hasB = array_key_exists('bps', $row);
            $hasA = array_key_exists('amount', $row);
            if ($hasB === $hasA) {
                self::fail('share_one_of');
            }
            $n = [$indexKey => $idx];
            if ($hasB) {
                $n['bps'] = self::int($row['bps'], 'bps', 0, 10000);
                $bps += $n['bps'];
            } else {
                $n['amount'] = self::int($row['amount'], 'amount', 0, 1_000_000_000_000);
            }
            $out[] = $n;
        }
        return [$out, $bps];
    }

    public static function validate(string $model, mixed $cfg, string $teamFormat, bool $isPaid): array
    {
        if ($cfg === null) {
            $cfg = [];
        }
        if (!is_array($cfg)) {
            self::fail('invalid_value', ['key' => 'payout_config']);
        }
        $common = [
            'remainder_policy' => $cfg['remainder_policy'] ?? 'platform',
            'sponsor_amount' => isset($cfg['sponsor_amount']) ? self::int($cfg['sponsor_amount'], 'sponsor_amount', 0, 1_000_000_000_000) : 0,
        ];
        if (!in_array($common['remainder_policy'], ['platform', 'undistributed'], true)) {
            self::fail('invalid_value', ['key' => 'remainder_policy']);
        }
        // Free rooms have no entry-fee pool; prizes there can only come from an explicit sponsor_amount
        // (platform-funded). Without it the distributable budget is 0 and settlement enforces that.

        switch ($model) {
            case 'none':
                self::allowKeys($cfg, self::COMMON);
                return ['remainder_policy' => 'platform', 'sponsor_amount' => 0];

            case 'team_placement':
                self::allowKeys($cfg, array_merge(self::COMMON, ['placements', 'member_split', 'loser_refund_bps', 'include_absent_in_loser_refund', 'include_absent_in_prize', 'awards', 'allow_individual_when_small']));
                if (empty($cfg['placements'])) {
                    self::fail('placements_required');
                }
                [$placements, $bps] = self::shareRows($cfg['placements'], 'place', 'placements');
                $awards = [];
                if (!empty($cfg['awards'])) {
                    if (!is_array($cfg['awards']) || !array_is_list($cfg['awards'])) {
                        self::fail('invalid_value', ['key' => 'awards']);
                    }
                    foreach ($cfg['awards'] as $a) {
                        if (!is_array($a)) {
                            self::fail('invalid_value', ['key' => 'awards']);
                        }
                        self::allowKeys($a, ['code', 'name', 'bps', 'amount']);
                        $code = (string) ($a['code'] ?? '');
                        if (!preg_match('/^[a-z0-9_]{2,32}$/', $code)) {
                            self::fail('invalid_value', ['key' => 'awards.code']);
                        }
                        $hasB = array_key_exists('bps', $a);
                        if ($hasB === array_key_exists('amount', $a)) {
                            self::fail('share_one_of');
                        }
                        $row = ['code' => $code, 'name' => mb_substr((string) ($a['name'] ?? $code), 0, 64)];
                        if ($hasB) {
                            $row['bps'] = self::int($a['bps'], 'bps', 0, 10000);
                            $bps += $row['bps'];
                        } else {
                            $row['amount'] = self::int($a['amount'], 'amount', 0, 1_000_000_000_000);
                        }
                        $awards[] = $row;
                    }
                }
                if ($bps > 10000) {
                    self::fail('bps_total');
                }
                $split = $cfg['member_split'] ?? 'equal';
                if (!in_array($split, ['equal', 'custom'], true)) {
                    self::fail('member_split');
                }
                return $common + [
                    'placements' => $placements,
                    'member_split' => $split,
                    'loser_refund_bps' => isset($cfg['loser_refund_bps']) ? self::int($cfg['loser_refund_bps'], 'loser_refund_bps', 0, 10000) : 0,
                    'include_absent_in_loser_refund' => (bool) ($cfg['include_absent_in_loser_refund'] ?? false),
                    'include_absent_in_prize' => (bool) ($cfg['include_absent_in_prize'] ?? false),
                    'awards' => $awards,
                    'allow_individual_when_small' => (bool) ($cfg['allow_individual_when_small'] ?? true),
                ];

            case 'individual':
                self::allowKeys($cfg, self::COMMON);
                return $common;

            case 'kill_based':
                self::allowKeys($cfg, array_merge(self::COMMON, ['per_kill_amount', 'budget', 'method', 'winner_selection', 'rank_awards', 'team_award_split', 'combined_budget', 'cap_rule']));
                $method = $cfg['method'] ?? 'per_kill';
                if (!in_array($method, ['per_kill', 'rank', 'combined'], true)) {
                    self::fail('invalid_value', ['key' => 'method']);
                }
                $sel = $cfg['winner_selection'] ?? 'none';
                if (!in_array($sel, ['none', 'top3_players', 'top3_teams'], true)) {
                    self::fail('invalid_value', ['key' => 'winner_selection']);
                }
                $out = $common + [
                    'method' => $method,
                    'per_kill_amount' => isset($cfg['per_kill_amount']) ? self::int($cfg['per_kill_amount'], 'per_kill_amount', 0, 1_000_000_000) : 0,
                    'budget' => null,
                    'winner_selection' => $sel,
                    'rank_awards' => [],
                    'team_award_split' => null,
                    'combined_budget' => null,
                    'cap_rule' => $cfg['cap_rule'] ?? 'block',
                ];
                if (!in_array($out['cap_rule'], ['block', 'proportional'], true)) {
                    self::fail('invalid_value', ['key' => 'cap_rule']);
                }
                if (in_array($method, ['per_kill', 'combined'], true)) {
                    if ($out['per_kill_amount'] <= 0) {
                        self::fail('per_kill_required');
                    }
                    if (!isset($cfg['budget'])) {
                        self::fail('budget_required');
                    }
                    $out['budget'] = self::int($cfg['budget'], 'budget', 0, 1_000_000_000_000);
                }
                if (in_array($method, ['rank', 'combined'], true)) {
                    if ($sel === 'none') {
                        self::fail('rank_awards_required');
                    }
                    [$rows, $bps] = self::shareRows($cfg['rank_awards'] ?? null, 'rank', 'rank_awards');
                    if (count($rows) > 3) {
                        self::fail('invalid_value', ['key' => 'rank_awards']);
                    }
                    if ($bps > 10000) {
                        self::fail('bps_total');
                    }
                    $out['rank_awards'] = $rows;
                    if ($sel === 'top3_teams') {
                        if ($teamFormat === 'solo') {
                            self::fail('format_incompatible');
                        }
                        $split = $cfg['team_award_split'] ?? null;
                        if (!in_array($split, ['equal', 'custom'], true)) {
                            self::fail('team_split_required');
                        }
                        $out['team_award_split'] = $split;
                    }
                } elseif ($sel !== 'none') {
                    self::fail('combined_budget_required');
                }
                if ($method === 'combined') {
                    if (!isset($cfg['combined_budget'])) {
                        self::fail('combined_budget_required');
                    }
                    $out['combined_budget'] = self::int($cfg['combined_budget'], 'combined_budget', 1, 1_000_000_000_000);
                }
                return $out;
        }
        self::fail('invalid_value', ['key' => 'payout_model']);
    }

    public static function refundPolicy(mixed $p, array $defaults): array
    {
        if ($p === null) {
            $p = [];
        }
        if (!is_array($p)) {
            throw ValidationException::field('refund_policy', 'rooms.refund_policy_invalid');
        }
        foreach (array_keys($p) as $k) {
            if (!in_array($k, ['cancel_refund_bps', 'leave_allowed', 'leave_refund_bps'], true)) {
                throw ValidationException::field('refund_policy', 'rooms.refund_policy_invalid');
            }
        }
        $out = array_merge($defaults, $p);
        foreach (['cancel_refund_bps', 'leave_refund_bps'] as $k) {
            if (!is_int($out[$k]) || $out[$k] < 0 || $out[$k] > 10000) {
                throw ValidationException::field('refund_policy', 'rooms.refund_policy_invalid');
            }
        }
        $out['leave_allowed'] = (bool) $out['leave_allowed'];
        return ['cancel_refund_bps' => $out['cancel_refund_bps'], 'leave_allowed' => $out['leave_allowed'], 'leave_refund_bps' => $out['leave_refund_bps']];
    }
}
