<?php

/**
 * Default values for runtime (database-backed) settings, grouped.
 * The Owner can override any of these through /api/v1/owner/settings/{group}.
 * Money values are integers in the smallest currency unit (Toman by default).
 * Percentages are basis points: 1000 bps = 10%.
 */

return [
    'app' => [
        'name' => 'KILLZONE',
        'logo_file_id' => null,
        'support_email' => '',
        'display_timezone' => 'Asia/Tehran',
        'currency' => 'toman',
        'about' => '',
    ],
    'modules' => [
        'rooms' => true,
        'teams' => true,
        'deposits' => true,
        'withdrawals' => true,
        'tickets' => true,
        'push' => false,
        'rankings' => true,
        'seasons' => true,
        'badges' => true,
        'banners' => true,
        'announcements' => true,
        'future_payment_gateway' => false,
    ],
    'maintenance' => [
        'enabled' => false,
    ],
    'otp' => [
        'ttl_seconds' => 300,
        'max_attempts' => 5,
        'per_email_per_hour' => 5,
        'per_ip_per_hour' => 20,
        'global_per_hour' => 1000,
        'cooldown_seconds' => 60,
        'cooldown_multiplier' => 2,
        'max_cooldown_seconds' => 900,
        'verify_per_ip_per_minute' => 20,
    ],
    'auth' => [
        'access_ttl_seconds' => 900,
        'refresh_ttl_days' => 30,
        'registration_token_ttl_seconds' => 900,
    ],
    'sessions' => [
        'min_age_days_to_revoke_others' => 5,
    ],
    'admin_security' => [
        'max_failures' => 5,
        'failure_window_seconds' => 900,
        'lockout_base_seconds' => 60,
        'lockout_max_seconds' => 3600,
        'allow_self_password_change' => true,
    ],
    'ip_protection' => [
        'auto_block_enabled' => true,
        'failure_threshold' => 40,
        'distinct_identifier_threshold' => 8,
        'window_seconds' => 600,
        'block_minutes' => 30,
        'max_block_minutes' => 1440,
    ],
    'rate_limits' => [
        // group => [max requests, window seconds]
        'public' => [120, 60],
        'search' => [30, 60],
        'uploads' => [20, 600],
        'financial' => [15, 60],
        'refresh' => [30, 60],
        'otp_verify' => [20, 60],
        'admin_login' => [20, 60],
        'messages' => [30, 60],
    ],
    'wallet' => [
        'min_withdraw_available_balance' => 5000,
        'min_withdraw_amount_exclusive' => 20000,
        'max_withdraw_amount' => 50000000,
        'destination_policy' => 'any_card',          // any_card | registered_card_only
        'card_change_requires_review' => true,
    ],
    'deposits' => [
        'min_amount' => 10000,
        'max_amount' => 100000000,
        'max_pending_per_user' => 3,
        'destination_cards' => [],                   // [{bank, card_number, holder}]
    ],
    'fees' => [
        'default_platform_fee_bps' => 1000,
        'min_platform_fee_bps' => 0,
        'max_platform_fee_bps' => 3000,
    ],
    'rooms' => [
        'capacity_limits' => [
            'battle_royale' => ['min' => 2, 'max' => 100],
            'multiplayer' => ['min' => 2, 'max' => 20],
        ],
        'default_refund_policy' => [
            'cancel_refund_bps' => 10000,
            'leave_allowed' => true,
            'leave_refund_bps' => 10000,
        ],
        'leader_auto_accept' => true,
        'release_code_on' => ['completed', 'cancelled'],
    ],
    'teams' => [
        'post_match_leave_policy' => 'immediate',    // immediate | leader_approval
        'max_active_teams_per_user' => 1,
    ],
    'seasons' => [
        'length_days' => 30,
        'auto_rollover' => true,
    ],
    'rankings' => [
        'default_leaderboard_size' => 30,
        'top_players_on_home' => 3,
    ],
    'uploads' => [
        'max_kb' => 5120,
        'daily_quota' => 60,
        'link_ttl_seconds' => 300,
    ],
    'tickets' => [
        'max_attachments' => 5,
        'max_message_length' => 4000,
    ],
    'banners' => [
        'allowed_external_hosts' => [],
        'internal_screens' => ['home', 'rooms', 'wallet', 'teams', 'tickets', 'leaderboard', 'profile', 'notifications'],
    ],
    'smtp' => [
        'host' => null,
        'port' => null,
        'encryption' => null,
        'username' => null,
        'password' => null,
        'from_email' => null,
        'from_name' => null,
    ],
    'firebase' => [
        'project_id' => null,
        'credentials_path' => null,
    ],
    'avatars' => [
        'allowed' => [
            'avatar_01', 'avatar_02', 'avatar_03', 'avatar_04', 'avatar_05', 'avatar_06',
            'avatar_07', 'avatar_08', 'avatar_09', 'avatar_10', 'avatar_11', 'avatar_12',
        ],
        // Rank-gated avatar frames. unlock_tier = rank tier position (1 = lowest,
        // e.g. 1 جام چوبی, 2 برنز, 3 نقره, 4 طلا, 5 افسانه). With the default tiers:
        // Wooden 0 frames, Bronze 1, Silver 2, Gold 4, Legend 6.
        'frames' => [
            ['key' => 'bronze', 'name' => 'قاب برنزی', 'animated' => false, 'unlock_tier' => 2],
            ['key' => 'silver', 'name' => 'بال نقره‌ای', 'animated' => false, 'unlock_tier' => 3],
            ['key' => 'gold_crown', 'name' => 'تاج طلایی', 'animated' => false, 'unlock_tier' => 4],
            ['key' => 'gold_blaze', 'name' => 'خورشید طلایی', 'animated' => true, 'unlock_tier' => 4],
            ['key' => 'legend_inferno', 'name' => 'دوزخ', 'animated' => true, 'unlock_tier' => 5],
            ['key' => 'legend_aurora', 'name' => 'شفق نئونی', 'animated' => true, 'unlock_tier' => 5],
        ],
    ],
    'privacy' => [
        'defaults' => [
            'show_codm_uid' => false,
            'show_rank' => true,
            'show_score' => true,
            'show_badges' => true,
            'show_matches' => true,
            'show_join_date' => true,
        ],
    ],
    'retention' => [
        'operational_log_days' => 30,
        'rate_limit_rows_hours' => 48,
        'idempotency_days' => 30,
    ],
];
