<?php

// Granular user restrictions and the restriction (capability) catalog.

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE restriction_types (
            code VARCHAR(64) NOT NULL PRIMARY KEY,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME(6) NOT NULL
        )$t",
        "CREATE TABLE user_restrictions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            type VARCHAR(64) NOT NULL,
            reason VARCHAR(1000) NOT NULL,
            issued_by BIGINT UNSIGNED NOT NULL,
            starts_at DATETIME(6) NOT NULL,
            ends_at DATETIME(6) NULL,
            status ENUM('active','lifted','expired') NOT NULL DEFAULT 'active',
            lifted_by BIGINT UNSIGNED NULL,
            lifted_at DATETIME(6) NULL,
            lift_reason VARCHAR(1000) NULL,
            created_at DATETIME(6) NOT NULL,
            KEY ix_ur_user (user_id, status, type),
            KEY ix_ur_status_end (status, ends_at),
            CONSTRAINT fk_ur_user FOREIGN KEY (user_id) REFERENCES users(id),
            CONSTRAINT fk_ur_type FOREIGN KEY (type) REFERENCES restriction_types(code),
            CONSTRAINT fk_ur_admin FOREIGN KEY (issued_by) REFERENCES admins(id)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS user_restrictions',
        'DROP TABLE IF EXISTS restriction_types',
    ],
];
