<?php

// Core infrastructure: settings, idempotency, rate limiting, cron locks, audit trail.

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE settings (
            group_name VARCHAR(64) NOT NULL PRIMARY KEY,
            value_json MEDIUMTEXT NOT NULL,
            updated_by BIGINT UNSIGNED NULL,
            updated_at DATETIME(6) NOT NULL
        )$t",
        "CREATE TABLE idempotency_keys (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            scope VARCHAR(64) NOT NULL,
            idem_key VARCHAR(100) NOT NULL,
            endpoint VARCHAR(191) NOT NULL,
            request_hash CHAR(64) NOT NULL,
            status ENUM('processing','completed') NOT NULL,
            response_status SMALLINT UNSIGNED NULL,
            response_body MEDIUMTEXT NULL,
            created_at DATETIME(6) NOT NULL,
            completed_at DATETIME(6) NULL,
            UNIQUE KEY uq_idem_scope_key (scope, idem_key),
            KEY ix_idem_created (created_at)
        )$t",
        "CREATE TABLE rate_limits (
            bucket CHAR(64) NOT NULL PRIMARY KEY,
            hits INT UNSIGNED NOT NULL,
            window_start DATETIME(6) NOT NULL,
            expires_at DATETIME(6) NOT NULL,
            KEY ix_rl_expires (expires_at)
        )$t",
        "CREATE TABLE cron_locks (
            name VARCHAR(64) NOT NULL PRIMARY KEY,
            token CHAR(32) NULL,
            locked_until DATETIME(6) NOT NULL,
            locked_at DATETIME(6) NULL,
            last_finished_at DATETIME(6) NULL
        )$t",
        "CREATE TABLE audit_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            actor_type VARCHAR(16) NOT NULL,
            actor_id BIGINT UNSIGNED NULL,
            action VARCHAR(100) NOT NULL,
            target_type VARCHAR(50) NULL,
            target_id VARCHAR(64) NULL,
            request_id VARCHAR(64) NULL,
            ip VARCHAR(45) NULL,
            before_json MEDIUMTEXT NULL,
            after_json MEDIUMTEXT NULL,
            meta_json MEDIUMTEXT NULL,
            created_at DATETIME(6) NOT NULL,
            KEY ix_audit_actor (actor_type, actor_id, created_at),
            KEY ix_audit_action (action, created_at),
            KEY ix_audit_target (target_type, target_id),
            KEY ix_audit_created (created_at)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS audit_logs',
        'DROP TABLE IF EXISTS cron_locks',
        'DROP TABLE IF EXISTS rate_limits',
        'DROP TABLE IF EXISTS idempotency_keys',
        'DROP TABLE IF EXISTS settings',
    ],
];
