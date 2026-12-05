<?php

// Uploaded files metadata (bytes live outside the web root in storage/uploads).

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE files (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            owner_type ENUM('user','admin') NOT NULL,
            owner_id BIGINT UNSIGNED NOT NULL,
            purpose ENUM('receipt','ticket','room_image','banner','badge','rank_icon','logo','announcement') NOT NULL,
            visibility ENUM('private','public') NOT NULL,
            storage_path VARCHAR(255) NOT NULL,
            mime VARCHAR(50) NOT NULL,
            size_bytes INT UNSIGNED NOT NULL,
            width SMALLINT UNSIGNED NULL,
            height SMALLINT UNSIGNED NULL,
            sha256 CHAR(64) NOT NULL,
            original_sha256 CHAR(64) NOT NULL,
            created_at DATETIME(6) NOT NULL,
            deleted_at DATETIME(6) NULL,
            UNIQUE KEY uq_files_public (public_id),
            KEY ix_files_owner (owner_type, owner_id, created_at),
            KEY ix_files_orig (original_sha256)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS files',
    ],
];
