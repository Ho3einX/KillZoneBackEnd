<?php

declare(strict_types=1);

namespace App\Modules\Results;

use App\Core\ApiException;
use App\Support\Money;

/**
 * Pure, deterministic settlement calculation (no I/O).
 *
 * Budget  = room pool balance (paid entry fees net of platform fee and refunds)
 *         + sponsor_amount (explicit platform-funded prize budget, optional).
 * Rounding: every share is floored; the exact integer remainder
 *         (budget - total distributed) is reported and handled by remainder_policy.
 * Team placement: loser refunds are computed first (percentage of each losing,
 *         non-absent player's OWN entry fee), placement/award percentages then
 *         apply to what is left. Disabled/unassigned awards return to the remainder.
 * Kill-based: per-kill total is never silently overpaid - it blocks unless the
 *         room explicitly configured cap_rule = proportional.
 */
final class SettlementCalculator
{
    /**
     * @param array<int, array{user_id:int, slot_number:int, absent:bool, fee:int}> $participants keyed by user_id
     * @return array{budget:int, pool:int, sponsor:int, lines:list<array>, total:int, remainder:int, rounding_remainder:int, unallocated:int}
     */
    public static function compute(array $room, array $cfg, array $participants, array $result, int $poolBalance): array
    {
        $sponsor = (int) ($cfg['sponsor_amount'] ?? 0);
        $budget = $poolBalance + $sponsor;
        $lines = [];
        $rounding = 0;
        $unallocated = 0;

        $slotMembers = function (int $slot, bool $includeAbsent) use ($participants): array {
            $m = array_values(array_filter($participants, fn ($p) => $p['slot_number'] === $slot && ($includeAbsent || !$p['absent'])));
            usort($m, fn ($a, $b) => $a['user_id'] <=> $b['user_id']);
            return $m;
        };
        $share = fn (array $row, int $base): int => isset($row['bps']) ? Money::bps($base, (int) $row['bps']) : (int) $row['amount'];

        switch ($result['mode']) {
            case 'none':
                break;

            case 'team':
                $placedSlots = array_column($result['placements'], 'slot_number');
                $lrBps = (int) ($cfg['loser_refund_bps'] ?? 0);
                $refundTotal = 0;
                if ($lrBps > 0) {
                    foreach ($participants as $p) {
                        if (in_array($p['slot_number'], $placedSlots, true)) {
                            continue;
                        }
                        if ($p['absent'] && empty($cfg['include_absent_in_loser_refund'])) {
                            continue;
                        }
                        $amt = Money::bps($p['fee'], $lrBps);
                        if ($amt > 0) {
                            $lines[] = ['user_id' => $p['user_id'], 'amount' => $amt, 'kind' => 'loser_refund', 'detail' => ['slot_number' => $p['slot_number']]];
                            $refundTotal += $amt;
                        }
                    }
                }
                if ($refundTotal > $budget) {
                    throw new ApiException('results.budget_exceeded', 422, ['total' => $refundTotal, 'budget' => $budget], [], 'budget_exceeded');
                }
                $base = $budget - $refundTotal;
                $placementRows = [];
                foreach ($cfg['placements'] ?? [] as $row) {
                    $placementRows[(int) $row['place']] = $row;
                }
                $assigned = [];
                foreach ($result['placements'] as $pl) {
                    if (!isset($placementRows[$pl['place']])) {
                        continue; // place without a configured prize row (e.g. 4th) earns nothing
                    }
                    $assigned[$pl['place']] = true;
                    $teamTotal = $share($placementRows[$pl['place']], $base);
                    $slot = $pl['slot_number'];
                    if (($cfg['member_split'] ?? 'equal') === 'custom') {
                        $custom = $result['team_members_custom'][$slot] ?? null;
                        if ($custom === null) {
                            throw new ApiException('results.winner_rule_missing', 422, [], [], 'winner_rule_missing');
                        }
                        $sum = array_sum(array_column($custom, 'amount'));
                        if ($sum > $teamTotal) {
                            throw new ApiException('results.budget_exceeded', 422, ['total' => $sum, 'budget' => $teamTotal], [], 'budget_exceeded');
                        }
                        foreach ($custom as $c) {
                            if ($c['amount'] > 0) {
                                $lines[] = ['user_id' => $c['user_id'], 'amount' => $c['amount'], 'kind' => 'prize', 'detail' => ['place' => $pl['place'], 'slot_number' => $slot, 'team_total' => $teamTotal]];
                            }
                        }
                        $unallocated += $teamTotal - $sum;
                    } else {
                        $members = $slotMembers($slot, !empty($cfg['include_absent_in_prize']));
                        if (!$members) {
                            $unallocated += $teamTotal;
                            continue;
                        }
                        [$each, $rem] = Money::split($teamTotal, count($members));
                        $rounding += $rem;
                        foreach ($members as $m) {
                            if ($each > 0) {
                                $lines[] = ['user_id' => $m['user_id'], 'amount' => $each, 'kind' => 'prize', 'detail' => ['place' => $pl['place'], 'slot_number' => $slot, 'team_total' => $teamTotal]];
                            }
                        }
                    }
                }
                foreach ($placementRows as $place => $row) {
                    if (!isset($assigned[$place])) {
                        $unallocated += $share($row, $base);
                    }
                }
                $awardRecipients = [];
                foreach ($result['awards'] as $a) {
                    $awardRecipients[$a['code']] = $a['user_id'];
                }
                foreach ($cfg['awards'] ?? [] as $award) {
                    $amt = $share($award, $base);
                    if (isset($awardRecipients[$award['code']])) {
                        if ($amt > 0) {
                            $lines[] = ['user_id' => $awardRecipients[$award['code']], 'amount' => $amt, 'kind' => 'award', 'detail' => ['code' => $award['code']]];
                        }
                    } else {
                        $unallocated += $amt;
                    }
                }
                break;

            case 'individual':
                foreach ($result['players'] as $p) {
                    if (($p['prize'] ?? 0) > 0) {
                        $lines[] = ['user_id' => $p['user_id'], 'amount' => $p['prize'], 'kind' => 'prize', 'detail' => ['individual' => true]];
                    }
                }
                break;

            case 'kill':
                $method = $cfg['method'] ?? 'per_kill';
                $cap = $budget;
                if ($method === 'per_kill') {
                    $cap = min($budget, (int) ($cfg['budget'] ?? 0));
                } elseif ($method === 'combined') {
                    $cap = min($budget, (int) ($cfg['combined_budget'] ?? 0));
                }
                $killLines = [];
                $killTotal = 0;
                if (in_array($method, ['per_kill', 'combined'], true)) {
                    $per = (int) $cfg['per_kill_amount'];
                    foreach ($result['players'] as $p) {
                        $pp = $participants[$p['user_id']] ?? null;
                        if (!$pp || $pp['absent']) {
                            continue; // absent players are not eligible
                        }
                        $amt = (int) ($p['kills'] ?? 0) * $per;
                        if ($amt > 0) {
                            $killLines[] = ['user_id' => $p['user_id'], 'amount' => $amt, 'kind' => 'kill_reward', 'detail' => ['kills' => (int) $p['kills'], 'per_kill' => $per]];
                            $killTotal += $amt;
                        }
                    }
                    $killCap = $method === 'per_kill' ? $cap : min($cap, (int) ($cfg['budget'] ?? $cap));
                    if ($killTotal > $killCap) {
                        if (($cfg['cap_rule'] ?? 'block') !== 'proportional') {
                            throw new ApiException('results.budget_exceeded', 422, ['total' => $killTotal, 'budget' => $killCap], [], 'budget_exceeded');
                        }
                        $scaled = 0;
                        foreach ($killLines as &$kl) {
                            $kl['amount'] = Money::scale($kl['amount'], $killCap, $killTotal);
                            $kl['detail']['capped'] = true;
                            $scaled += $kl['amount'];
                        }
                        unset($kl);
                        $rounding += $killCap - $scaled;
                        $killTotal = $scaled;
                    }
                }
                $lines = array_merge($lines, array_values(array_filter($killLines, fn ($l) => $l['amount'] > 0)));
                if (in_array($method, ['rank', 'combined'], true)) {
                    $rankBase = $method === 'rank' ? $budget : $cap;
                    $byRank = [];
                    foreach ($result['winners'] as $w) {
                        $byRank[$w['rank']] = $w;
                    }
                    foreach ($cfg['rank_awards'] ?? [] as $row) {
                        $amt = $share($row, $rankBase);
                        $w = $byRank[(int) $row['rank']] ?? null;
                        if (!$w) {
                            $unallocated += $amt;
                            continue;
                        }
                        if (isset($w['user_id'])) {
                            if ($amt > 0) {
                                $lines[] = ['user_id' => $w['user_id'], 'amount' => $amt, 'kind' => 'prize', 'detail' => ['rank' => $row['rank']]];
                            }
                            continue;
                        }
                        // top-3 teams: explicit split rule only
                        if (($cfg['team_award_split'] ?? null) === 'custom') {
                            $sum = array_sum(array_column($w['members'] ?? [], 'amount'));
                            if ($sum > $amt) {
                                throw new ApiException('results.budget_exceeded', 422, ['total' => $sum, 'budget' => $amt], [], 'budget_exceeded');
                            }
                            foreach ($w['members'] as $m) {
                                if ($m['amount'] > 0) {
                                    $lines[] = ['user_id' => $m['user_id'], 'amount' => $m['amount'], 'kind' => 'prize', 'detail' => ['rank' => $row['rank'], 'slot_number' => $w['slot_number']]];
                                }
                            }
                            $unallocated += $amt - $sum;
                        } elseif (($cfg['team_award_split'] ?? null) === 'equal') {
                            $members = $slotMembers($w['slot_number'], false);
                            if (!$members) {
                                $unallocated += $amt;
                                continue;
                            }
                            [$each, $rem] = Money::split($amt, count($members));
                            $rounding += $rem;
                            foreach ($members as $m) {
                                if ($each > 0) {
                                    $lines[] = ['user_id' => $m['user_id'], 'amount' => $each, 'kind' => 'prize', 'detail' => ['rank' => $row['rank'], 'slot_number' => $w['slot_number']]];
                                }
                            }
                        } else {
                            throw new ApiException('results.winner_rule_missing', 422, [], [], 'winner_rule_missing');
                        }
                    }
                    $total = array_sum(array_column($lines, 'amount'));
                    if ($total > $cap) {
                        throw new ApiException('results.budget_exceeded', 422, ['total' => $total, 'budget' => $cap], [], 'budget_exceeded');
                    }
                }
                break;
        }

        $total = array_sum(array_column($lines, 'amount'));
        if ($total > $budget) {
            throw new ApiException('results.budget_exceeded', 422, ['total' => $total, 'budget' => $budget], [], 'budget_exceeded');
        }
        // deterministic order
        usort($lines, fn ($a, $b) => [$a['kind'], $a['user_id']] <=> [$b['kind'], $b['user_id']]);
        return [
            'budget' => $budget,
            'pool' => $poolBalance,
            'sponsor' => $sponsor,
            'lines' => $lines,
            'total' => $total,
            'remainder' => $budget - $total,
            'rounding_remainder' => $rounding,
            'unallocated' => $unallocated,
        ];
    }
}
