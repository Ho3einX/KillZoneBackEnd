<?php

// Home banners with validated click actions.

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE banners (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            title VARCHAR(150) NOT NULL,
            description VARCHAR(1000) NULL,
            image_file_id CHAR(36) NULL,
            action_type ENUM('none','external_url','internal_screen','room','tournament') NOT NULL DEFAULT 'none',
            action_value VARCHAR(2000) NULL,
            starts_at DATETIME(6) NULL,
            ends_at DATETIME(6) NULL,
            sort_order SMALLINT NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            archived_at DATETIME(6) NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_banner_public (public_id),
            KEY ix_banner_active (active, archived_at, sort_order)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS banners',
    ],
];
