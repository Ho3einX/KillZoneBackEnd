<?php

declare(strict_types=1);

namespace App\Modules\Rooms;

use App\Core\Clock;
use App\Core\Lang;
use App\Support\Money;

final class RoomPresenter
{
    public static function displayName(array $room): string
    {
        return Lang::get('rooms.display_name', [
            'game' => Lang::label('game_type_display', $room['game_type']),
            'code' => (string) $room['display_code'],
        ]);
    }

    public static function present(array $room, bool $staff = false): array
    {
        $payoutConfig = $room['payout_config'] ? json_decode($room['payout_config'], true) : [];
        $refund = json_decode($room['refund_policy'], true) ?: [];
        $fee = (int) $room['entry_fee'];
        $out = [
            'id' => $room['public_id'],
            'display_name' => self::displayName($room),
            'code' => (int) $room['display_code'],
            'kind' => $room['kind'],
            'kind_label' => Lang::label('room_kind', $room['kind']),
            'game_type' => $room['game_type'],
            'game_type_label' => Lang::label('game_type', $room['game_type']),
            'team_format' => $room['team_format'],
            'team_format_label' => Lang::label('team_format', $room['team_format']),
            'player_capacity' => (int) $room['player_capacity'],
            'slot_size' => (int) $room['slot_size'],
            'slot_count' => (int) $room['slot_count'],
            'registered_count' => (int) $room['registered_count'],
            'free_seats' => (int) $room['player_capacity'] - (int) $room['registered_count'],
            'is_free' => !(bool) $room['is_paid'],
            'entry_fee' => $fee,
            'entry_fee_label' => $fee > 0 ? Lang::get('common.amount_toman', ['amount' => number_format($fee)]) : Lang::get('rooms.free_room'),
            'platform_fee_bps' => (int) $room['platform_fee_bps'],
            'platform_fee_per_entry' => Money::bps($fee, (int) $room['platform_fee_bps']),
            'refund_policy' => $refund,
            'payout_model' => $room['payout_model'],
            'payout_model_label' => Lang::label('payout_model', $room['payout_model']),
            'payout_config' => $payoutConfig,
            'projection' => self::projection($room, $payoutConfig),
            'description' => $room['description'],
            'rules' => $room['rules'],
            'image_file_id' => $room['image_file_id'],
            'start_mode' => $room['start_mode'],
            'start_at' => Clock::iso($room['start_at']),
            'registration_deadline' => Clock::iso($room['registration_deadline']),
            'status' => $room['status'],
            'status_label' => Lang::label('room_status', $room['status']),
            'started_at' => Clock::iso($room['started_at']),
            'completed_at' => Clock::iso($room['completed_at']),
            'cancelled_at' => Clock::iso($room['cancelled_at']),
            'created_at' => Clock::iso($room['created_at']),
        ];
        if ($staff) {
            $out['paid_entries_total'] = (int) $room['paid_entries_total'];
            $out['platform_fee_total'] = (int) $room['platform_fee_total'];
            $out['first_registration_at'] = Clock::iso($room['first_registration_at']);
            $out['cancel_reason'] = $room['cancel_reason'];
            $out['financial_terms_locked'] = $room['first_registration_at'] !== null;
        }
        return $out;
    }

    /**
     * Estimated prize distribution. Clearly labeled an estimate until actual
     * participants and final results are known.
     */
    public static function projection(array $room, array $cfg): array
    {
        $fee = (int) $room['entry_fee'];
        $bps = (int) $room['platform_fee_bps'];
        $netPerEntry = $fee - Money::bps($fee, $bps);
        $sponsor = (int) ($cfg['sponsor_amount'] ?? 0);
        $current = $netPerEntry * (int) $room['registered_count'] + $sponsor;
        $full = $netPerEntry * (int) $room['player_capacity'] + $sponsor;
        $rows = [];
        $source = match ($room['payout_model']) {
            'team_placement' => $cfg['placements'] ?? [],
            'kill_based' => $cfg['rank_awards'] ?? [],
            default => [],
        };
        foreach ($source as $row) {
            $key = isset($row['place']) ? 'place' : 'rank';
            $rows[] = [
                $key => $row[$key],
                'estimated_at_current' => isset($row['bps']) ? Money::bps($current, $row['bps']) : (int) $row['amount'],
                'estimated_at_full_capacity' => isset($row['bps']) ? Money::bps($full, $row['bps']) : (int) $row['amount'],
            ];
        }
        return [
            'is_estimate' => true,
            'note' => Lang::get('rooms.estimate_note'),
            'distributable_at_current' => $current,
            'distributable_at_full_capacity' => $full,
            'per_kill_amount' => $room['payout_model'] === 'kill_based' ? (int) ($cfg['per_kill_amount'] ?? 0) : null,
            'kill_budget' => $room['payout_model'] === 'kill_based' ? ($cfg['budget'] ?? null) : null,
            'rows' => $rows,
        ];
    }
}
