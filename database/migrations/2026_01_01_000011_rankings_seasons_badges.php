<?php

// Rank tiers, seasons, idempotent rollovers, season archives, immutable score history, badges.

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE rank_tiers (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(64) NOT NULL,
            icon_file_id CHAR(36) NULL,
            sort_order SMALLINT UNSIGNED NOT NULL,
            min_score INT UNSIGNED NOT NULL COMMENT 'inclusive',
            max_score INT UNSIGNED NULL COMMENT 'exclusive; NULL = no upper bound',
            leaderboard_size SMALLINT UNSIGNED NOT NULL DEFAULT 30,
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_tier_min (min_score),
            KEY ix_tier_order (sort_order)
        )$t",
        "CREATE TABLE seasons (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            number INT UNSIGNED NOT NULL,
            name VARCHAR(100) NOT NULL,
            starts_at DATETIME(6) NOT NULL,
            ends_at DATETIME(6) NOT NULL,
            status ENUM('active','archived') NOT NULL DEFAULT 'active',
            active_flag TINYINT NULL DEFAULT 1,
            archived_at DATETIME(6) NULL,
            created_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_season_number (number),
            UNIQUE KEY uq_season_active (active_flag)
        )$t",
        "CREATE TABLE season_rollovers (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            from_season_id INT UNSIGNED NOT NULL,
            to_season_id INT UNSIGNED NULL,
            `trigger` ENUM('manual','cron') NOT NULL,
            actor_id BIGINT UNSIGNED NULL,
            users_affected INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_rollover_public (public_id),
            UNIQUE KEY uq_rollover_from (from_season_id),
            CONSTRAINT fk_rollover_from FOREIGN KEY (from_season_id) REFERENCES seasons(id)
        )$t",
        "CREATE TABLE season_archives (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            season_id INT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            score INT UNSIGNED NOT NULL,
            rank_tier_id INT UNSIGNED NULL,
            rank_name VARCHAR(64) NULL,
            position_in_rank INT UNSIGNED NULL,
            score_achieved_at DATETIME(6) NOT NULL,
            created_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_archive_user (season_id, user_id),
            KEY ix_archive_board (season_id, rank_tier_id, position_in_rank),
            CONSTRAINT fk_archive_season FOREIGN KEY (season_id) REFERENCES seasons(id),
            CONSTRAINT fk_archive_user FOREIGN KEY (user_id) REFERENCES users(id)
        )$t",
        "CREATE TABLE score_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            season_id INT UNSIGNED NULL,
            previous_score INT UNSIGNED NOT NULL,
            delta INT NOT NULL,
            new_score INT UNSIGNED NOT NULL,
            reason VARCHAR(500) NULL,
            source ENUM('result','result_reversal','manual','rollover') NOT NULL,
            room_id BIGINT UNSIGNED NULL,
            result_version INT UNSIGNED NULL,
            admin_id BIGINT UNSIGNED NULL,
            rollover_id BIGINT UNSIGNED NULL,
            created_at DATETIME(6) NOT NULL,
            KEY ix_sh_user (user_id, id),
            KEY ix_sh_room (room_id, result_version, source),
            KEY ix_sh_season (season_id),
            CONSTRAINT fk_sh_user FOREIGN KEY (user_id) REFERENCES users(id)
        )$t",
        "CREATE TABLE badges (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            name VARCHAR(100) NOT NULL,
            description VARCHAR(1000) NULL,
            category VARCHAR(50) NULL,
            image_file_id CHAR(36) NULL,
            expires_at DATETIME(6) NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_badge_public (public_id)
        )$t",
        "CREATE TABLE user_badges (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            badge_id INT UNSIGNED NOT NULL,
            status ENUM('active','revoked') NOT NULL DEFAULT 'active',
            active_flag TINYINT NULL DEFAULT 1,
            granted_by BIGINT UNSIGNED NOT NULL,
            reason VARCHAR(500) NULL,
            granted_at DATETIME(6) NOT NULL,
            expires_at DATETIME(6) NULL,
            revoked_by BIGINT UNSIGNED NULL,
            revoked_at DATETIME(6) NULL,
            revoke_reason VARCHAR(500) NULL,
            UNIQUE KEY uq_ub_active (user_id, badge_id, active_flag),
            KEY ix_ub_user (user_id, status),
            CONSTRAINT fk_ub_user FOREIGN KEY (user_id) REFERENCES users(id),
            CONSTRAINT fk_ub_badge FOREIGN KEY (badge_id) REFERENCES badges(id)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS user_badges',
        'DROP TABLE IF EXISTS badges',
        'DROP TABLE IF EXISTS score_history',
        'DROP TABLE IF EXISTS season_archives',
        'DROP TABLE IF EXISTS season_rollovers',
        'DROP TABLE IF EXISTS seasons',
        'DROP TABLE IF EXISTS rank_tiers',
    ],
];
