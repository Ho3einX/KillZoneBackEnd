<?php

// Match results (draft/published with full revision history) and prize settlements.

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE room_results (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            room_id BIGINT UNSIGNED NOT NULL,
            status ENUM('draft','published') NOT NULL DEFAULT 'draft',
            version INT UNSIGNED NOT NULL DEFAULT 1,
            payload MEDIUMTEXT NOT NULL,
            entered_by BIGINT UNSIGNED NOT NULL,
            edited_by BIGINT UNSIGNED NULL,
            published_by BIGINT UNSIGNED NULL,
            published_at DATETIME(6) NULL,
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_result_room (room_id),
            CONSTRAINT fk_result_room FOREIGN KEY (room_id) REFERENCES rooms(id)
        )$t",
        "CREATE TABLE room_result_revisions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            result_id BIGINT UNSIGNED NOT NULL,
            version INT UNSIGNED NOT NULL,
            action ENUM('save_draft','publish','correct') NOT NULL,
            status VARCHAR(16) NOT NULL,
            payload MEDIUMTEXT NOT NULL,
            actor_type VARCHAR(16) NOT NULL,
            actor_id BIGINT UNSIGNED NOT NULL,
            reason VARCHAR(1000) NULL,
            created_at DATETIME(6) NOT NULL,
            KEY ix_rrev_result (result_id, id),
            CONSTRAINT fk_rrev_result FOREIGN KEY (result_id) REFERENCES room_results(id)
        )$t",
        "CREATE TABLE settlements (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            room_id BIGINT UNSIGNED NOT NULL,
            result_version INT UNSIGNED NOT NULL,
            status ENUM('finalized','reversed') NOT NULL DEFAULT 'finalized',
            active_flag TINYINT NULL DEFAULT 1 COMMENT 'one active (non-reversed) settlement per room',
            idempotency_key VARCHAR(150) NOT NULL,
            preview_hash CHAR(64) NOT NULL,
            journal_id BIGINT UNSIGNED NULL,
            reversal_journal_id BIGINT UNSIGNED NULL,
            budget BIGINT NOT NULL,
            total_distributed BIGINT NOT NULL,
            remainder BIGINT NOT NULL,
            remainder_policy VARCHAR(16) NOT NULL,
            breakdown MEDIUMTEXT NOT NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME(6) NOT NULL,
            reversed_by BIGINT UNSIGNED NULL,
            reversed_at DATETIME(6) NULL,
            reverse_reason VARCHAR(1000) NULL,
            UNIQUE KEY uq_settle_public (public_id),
            UNIQUE KEY uq_settle_active (room_id, active_flag),
            UNIQUE KEY uq_settle_idem (idempotency_key),
            UNIQUE KEY uq_settle_version (room_id, result_version),
            CONSTRAINT fk_settle_room FOREIGN KEY (room_id) REFERENCES rooms(id)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS settlements',
        'DROP TABLE IF EXISTS room_result_revisions',
        'DROP TABLE IF EXISTS room_results',
    ],
];
