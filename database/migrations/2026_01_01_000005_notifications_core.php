<?php

// In-app notifications (persisted) and the push delivery outbox (cron-driven, retryable).

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE notifications (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            recipient_type ENUM('user','admin') NOT NULL,
            recipient_id BIGINT UNSIGNED NOT NULL,
            type VARCHAR(64) NOT NULL,
            title VARCHAR(255) NOT NULL,
            body TEXT NOT NULL,
            deep_link_type VARCHAR(32) NULL,
            deep_link_id VARCHAR(64) NULL,
            data_json TEXT NULL,
            read_at DATETIME(6) NULL,
            created_at DATETIME(6) NOT NULL,
            KEY ix_notif_recipient (recipient_type, recipient_id, read_at, id),
            KEY ix_notif_created (created_at)
        )$t",
        "CREATE TABLE push_outbox (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            notification_id BIGINT UNSIGNED NOT NULL,
            status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            next_attempt_at DATETIME(6) NOT NULL,
            last_error VARCHAR(255) NULL,
            created_at DATETIME(6) NOT NULL,
            sent_at DATETIME(6) NULL,
            UNIQUE KEY uq_outbox_notification (notification_id),
            KEY ix_outbox_due (status, next_attempt_at),
            CONSTRAINT fk_outbox_notification FOREIGN KEY (notification_id) REFERENCES notifications(id)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS push_outbox',
        'DROP TABLE IF EXISTS notifications',
    ],
];
