<?php

declare(strict_types=1);

namespace App\Modules\Users;

use App\Core\Clock;
use App\Core\Lang;

/** Serializers for user records. Public serializer applies privacy filtering server-side. */
final class UserPresenter
{
    /** Private (self) view: the user's own account. Never includes full card numbers. */
    public static function private(array $u, array $privacyDefaults = []): array
    {
        return [
            'id' => $u['public_id'],
            'email' => $u['email'],
            'codm_uid' => $u['codm_uid'],
            'codm_username' => $u['codm_username'],
            'phone' => $u['phone'],
            'display_name' => $u['display_name'],
            'avatar' => $u['avatar'],
            'avatar_frame' => AvatarFrames::forRow($u),
            'avatar_frame_choice' => $u['avatar_frame'] ?? null ?: AvatarFrames::AUTO,
            'status' => $u['status'],
            'status_label' => Lang::label('account_status', $u['status']),
            'score' => (int) $u['score'],
            'privacy' => self::privacy($u, $privacyDefaults),
            'bank_card' => $u['card_masked'] ? [
                'masked' => $u['card_masked'],
                'holder' => $u['card_holder'],
                'confirmed_at' => Clock::iso($u['card_confirmed_at']),
            ] : null,
            'joined_at' => Clock::iso($u['created_at']),
        ];
    }

    public static function privacy(array $u, array $defaults): array
    {
        $p = json_decode((string) ($u['privacy_json'] ?? ''), true);
        return array_merge($defaults, is_array($p) ? array_intersect_key($p, $defaults) : []);
    }

    /** Minimal safe reference (lists, teams, rooms). */
    public static function brief(array $u): array
    {
        return [
            'id' => $u['public_id'],
            'display_name' => $u['display_name'],
            'avatar' => $u['avatar'],
            'avatar_frame' => AvatarFrames::forRow($u),
        ];
    }

    /** Staff view: includes private contact fields but masks bank card. */
    public static function admin(array $u): array
    {
        return [
            'id' => $u['public_id'],
            'internal_id' => (int) $u['id'],
            'email' => $u['email'],
            'codm_uid' => $u['codm_uid'],
            'codm_username' => $u['codm_username'],
            'phone' => $u['phone'],
            'display_name' => $u['display_name'],
            'avatar' => $u['avatar'],
            'avatar_frame' => AvatarFrames::forRow($u),
            'status' => $u['status'],
            'status_label' => Lang::label('account_status', $u['status']),
            'status_until' => Clock::iso($u['status_until']),
            'status_reason' => $u['status_reason'],
            'score' => (int) $u['score'],
            'card_masked' => $u['card_masked'],
            'card_holder' => $u['card_holder'],
            'created_at' => Clock::iso($u['created_at']),
        ];
    }
}
