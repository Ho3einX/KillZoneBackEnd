<?php

// Manual card-to-card deposits and withdrawal requests (reserved funds).

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE deposits (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            amount BIGINT UNSIGNED NOT NULL,
            transfer_reference VARCHAR(64) NOT NULL,
            reference_flag TINYINT NULL DEFAULT 1 COMMENT '1 while pending/approved; NULL when rejected (reference may be resubmitted)',
            source_card_last4 CHAR(4) NULL,
            transferred_at DATETIME(6) NULL,
            receipt_file_id CHAR(36) NULL,
            receipt_sha256 CHAR(64) NULL,
            receipt_flag TINYINT NULL DEFAULT 1,
            status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
            reviewed_by BIGINT UNSIGNED NULL,
            reviewed_at DATETIME(6) NULL,
            decision_reason VARCHAR(500) NULL,
            journal_id BIGINT UNSIGNED NULL,
            user_note VARCHAR(500) NULL,
            created_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_dep_public (public_id),
            UNIQUE KEY uq_dep_reference (transfer_reference, reference_flag),
            UNIQUE KEY uq_dep_receipt (receipt_sha256, receipt_flag),
            KEY ix_dep_user (user_id, created_at),
            KEY ix_dep_status (status, created_at),
            KEY ix_dep_reviewed (status, reviewed_at),
            CONSTRAINT fk_dep_user FOREIGN KEY (user_id) REFERENCES users(id)
        )$t",
        "CREATE TABLE withdrawals (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            amount BIGINT UNSIGNED NOT NULL,
            status ENUM('pending','approved','processing','completed','rejected','cancelled') NOT NULL DEFAULT 'pending',
            destination_source ENUM('registered','custom') NOT NULL,
            destination_card_enc TEXT NOT NULL,
            destination_masked VARCHAR(19) NOT NULL,
            destination_holder VARCHAR(100) NOT NULL,
            reserve_journal_id BIGINT UNSIGNED NULL,
            release_journal_id BIGINT UNSIGNED NULL,
            payout_journal_id BIGINT UNSIGNED NULL,
            reviewed_by BIGINT UNSIGNED NULL,
            reviewed_at DATETIME(6) NULL,
            processed_by BIGINT UNSIGNED NULL,
            processed_at DATETIME(6) NULL,
            completed_at DATETIME(6) NULL,
            payout_reference VARCHAR(64) NULL,
            reason VARCHAR(500) NULL,
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_wd_public (public_id),
            KEY ix_wd_user (user_id, created_at),
            KEY ix_wd_status (status, created_at),
            CONSTRAINT fk_wd_user FOREIGN KEY (user_id) REFERENCES users(id)
        )$t",
        "CREATE TABLE withdrawal_status_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            withdrawal_id BIGINT UNSIGNED NOT NULL,
            from_status VARCHAR(16) NULL,
            to_status VARCHAR(16) NOT NULL,
            actor_type VARCHAR(16) NOT NULL,
            actor_id BIGINT UNSIGNED NULL,
            reason VARCHAR(500) NULL,
            created_at DATETIME(6) NOT NULL,
            KEY ix_wsh_wd (withdrawal_id, id),
            CONSTRAINT fk_wsh_wd FOREIGN KEY (withdrawal_id) REFERENCES withdrawals(id)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS withdrawal_status_history',
        'DROP TABLE IF EXISTS withdrawals',
        'DROP TABLE IF EXISTS deposits',
    ],
];
