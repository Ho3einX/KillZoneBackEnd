<?php

// Wallets, double-entry journals and immutable ledger entries, bank card change requests.
// The application never UPDATEs or DELETEs journals/ledger_entries; corrections are new reversal journals.

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE wallets (
            user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            available BIGINT NOT NULL DEFAULT 0,
            reserved BIGINT NOT NULL DEFAULT 0,
            updated_at DATETIME(6) NOT NULL,
            CONSTRAINT chk_wallet_available CHECK (available >= 0),
            CONSTRAINT chk_wallet_reserved CHECK (reserved >= 0),
            CONSTRAINT fk_wallet_user FOREIGN KEY (user_id) REFERENCES users(id)
        )$t",
        "CREATE TABLE journals (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            type VARCHAR(40) NOT NULL,
            idempotency_key VARCHAR(150) NULL,
            reference_type VARCHAR(40) NULL,
            reference_id VARCHAR(64) NULL,
            description_key VARCHAR(100) NULL,
            description_params TEXT NULL,
            reversal_of_journal_id BIGINT UNSIGNED NULL,
            created_by_type VARCHAR(16) NOT NULL,
            created_by_id BIGINT UNSIGNED NULL,
            memo VARCHAR(500) NULL,
            created_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_journal_public (public_id),
            UNIQUE KEY uq_journal_idem (idempotency_key),
            UNIQUE KEY uq_journal_reversal (reversal_of_journal_id),
            KEY ix_journal_ref (reference_type, reference_id),
            KEY ix_journal_type (type, created_at)
        )$t",
        "CREATE TABLE ledger_entries (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            journal_id BIGINT UNSIGNED NOT NULL,
            account_type ENUM('user_available','user_reserved','room_pool','platform_revenue','platform_sponsor','external','adjustment') NOT NULL,
            account_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            amount BIGINT NOT NULL,
            entry_type VARCHAR(40) NOT NULL,
            balance_after BIGINT NULL,
            created_at DATETIME(6) NOT NULL,
            KEY ix_ledger_account (account_type, account_id, id),
            KEY ix_ledger_journal (journal_id),
            KEY ix_ledger_type (entry_type, created_at),
            CONSTRAINT fk_ledger_journal FOREIGN KEY (journal_id) REFERENCES journals(id)
        )$t",
        "CREATE TABLE card_change_requests (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            card_number_enc TEXT NOT NULL,
            card_masked VARCHAR(19) NOT NULL,
            card_holder VARCHAR(100) NOT NULL,
            status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
            pending_flag TINYINT NULL DEFAULT 1,
            user_confirmed_at DATETIME(6) NOT NULL,
            reviewed_by BIGINT UNSIGNED NULL,
            reviewed_at DATETIME(6) NULL,
            review_reason VARCHAR(500) NULL,
            created_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_ccr_pending (user_id, pending_flag),
            KEY ix_ccr_status (status, created_at),
            CONSTRAINT fk_ccr_user FOREIGN KEY (user_id) REFERENCES users(id)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS card_change_requests',
        'DROP TABLE IF EXISTS ledger_entries',
        'DROP TABLE IF EXISTS journals',
        'DROP TABLE IF EXISTS wallets',
    ],
];
