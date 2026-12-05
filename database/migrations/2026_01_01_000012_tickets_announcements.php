<?php

// Support tickets (one unresolved ticket per user enforced by a unique key), announcements.

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE ticket_categories (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(32) NOT NULL,
            name VARCHAR(100) NOT NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_tc_code (code)
        )$t",
        "CREATE TABLE tickets (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            category_id INT UNSIGNED NOT NULL,
            title VARCHAR(150) NOT NULL,
            status ENUM('pending','open','cancelled','closed') NOT NULL DEFAULT 'pending',
            active_flag TINYINT NULL DEFAULT 1 COMMENT '1 while pending/open; NULL once cancelled/closed => one unresolved ticket per user',
            assigned_admin_id BIGINT UNSIGNED NULL,
            opened_at DATETIME(6) NULL,
            closed_at DATETIME(6) NULL,
            closed_by_type VARCHAR(16) NULL,
            closed_by_id BIGINT UNSIGNED NULL,
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_ticket_public (public_id),
            UNIQUE KEY uq_ticket_one_active (user_id, active_flag),
            KEY ix_ticket_status (status, updated_at),
            CONSTRAINT fk_ticket_user FOREIGN KEY (user_id) REFERENCES users(id),
            CONSTRAINT fk_ticket_cat FOREIGN KEY (category_id) REFERENCES ticket_categories(id)
        )$t",
        "CREATE TABLE ticket_messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ticket_id BIGINT UNSIGNED NOT NULL,
            author_type ENUM('user','admin','owner','system') NOT NULL,
            author_id BIGINT UNSIGNED NULL,
            body TEXT NOT NULL,
            created_at DATETIME(6) NOT NULL,
            KEY ix_tm_ticket (ticket_id, id),
            CONSTRAINT fk_tmsg_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id)
        )$t",
        "CREATE TABLE ticket_attachments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            message_id BIGINT UNSIGNED NOT NULL,
            file_id CHAR(36) NOT NULL,
            created_at DATETIME(6) NOT NULL,
            KEY ix_ta_msg (message_id),
            CONSTRAINT fk_ta_msg FOREIGN KEY (message_id) REFERENCES ticket_messages(id)
        )$t",
        "CREATE TABLE ticket_status_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ticket_id BIGINT UNSIGNED NOT NULL,
            from_status VARCHAR(16) NULL,
            to_status VARCHAR(16) NOT NULL,
            actor_type VARCHAR(16) NOT NULL,
            actor_id BIGINT UNSIGNED NULL,
            created_at DATETIME(6) NOT NULL,
            KEY ix_tsh_ticket (ticket_id, id),
            CONSTRAINT fk_tsh_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id)
        )$t",
        "CREATE TABLE announcements (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            title VARCHAR(200) NOT NULL,
            body TEXT NOT NULL,
            audience ENUM('all_users','rank_tier','staff') NOT NULL DEFAULT 'all_users',
            audience_value VARCHAR(64) NULL,
            image_file_id CHAR(36) NULL,
            starts_at DATETIME(6) NULL,
            ends_at DATETIME(6) NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            notify TINYINT(1) NOT NULL DEFAULT 0,
            notified_at DATETIME(6) NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            archived_at DATETIME(6) NULL,
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_ann_public (public_id),
            KEY ix_ann_active (active, starts_at, ends_at)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS announcements',
        'DROP TABLE IF EXISTS ticket_status_history',
        'DROP TABLE IF EXISTS ticket_attachments',
        'DROP TABLE IF EXISTS ticket_messages',
        'DROP TABLE IF EXISTS tickets',
        'DROP TABLE IF EXISTS ticket_categories',
    ],
];
