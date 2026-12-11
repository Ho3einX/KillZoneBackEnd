<?php

// Mobile app releases for the in-app updater (check, mandatory flag, notes, APK link).

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE app_releases (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            platform ENUM('android','ios') NOT NULL DEFAULT 'android',
            version_name VARCHAR(32) NOT NULL,
            build_number INT UNSIGNED NOT NULL,
            min_supported_build INT UNSIGNED NULL,
            is_mandatory TINYINT(1) NOT NULL DEFAULT 0,
            title VARCHAR(150) NULL,
            release_notes TEXT NOT NULL,
            download_url VARCHAR(2000) NOT NULL,
            file_size BIGINT UNSIGNED NULL,
            sha256 CHAR(64) NULL,
            published TINYINT(1) NOT NULL DEFAULT 1,
            published_at DATETIME(6) NULL,
            archived_at DATETIME(6) NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_app_release_public (public_id),
            UNIQUE KEY uq_app_release_build (platform, build_number),
            KEY ix_app_release_live (platform, published, archived_at, build_number)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS app_releases',
    ],
];
