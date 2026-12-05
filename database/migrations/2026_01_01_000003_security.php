<?php

// IP blocklist (manual Owner blocks and temporary automatic blocks).

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE ip_blocks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ip VARCHAR(45) NOT NULL,
            reason VARCHAR(500) NOT NULL,
            source ENUM('manual','auto') NOT NULL,
            created_by BIGINT UNSIGNED NULL,
            expires_at DATETIME(6) NULL,
            created_at DATETIME(6) NOT NULL,
            unblocked_at DATETIME(6) NULL,
            unblocked_by BIGINT UNSIGNED NULL,
            unblock_reason VARCHAR(500) NULL,
            KEY ix_ipb_ip (ip, unblocked_at, expires_at),
            KEY ix_ipb_created (created_at)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS ip_blocks',
    ],
];
