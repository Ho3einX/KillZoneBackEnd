<?php

// Teams: membership, join requests (invite code), leave requests (post-match policy).
// Teams are never physically deleted (status = deleted, history preserved).

$t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
    'up' => [
        "CREATE TABLE teams (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) NOT NULL,
            name VARCHAR(64) NOT NULL,
            size TINYINT UNSIGNED NOT NULL,
            invite_code VARCHAR(16) NOT NULL,
            leader_user_id BIGINT UNSIGNED NOT NULL,
            status ENUM('active','deleted') NOT NULL DEFAULT 'active',
            active_flag TINYINT NULL DEFAULT 1 COMMENT '1 while active, NULL when deleted (unique active names)',
            deleted_at DATETIME(6) NULL,
            deleted_by BIGINT UNSIGNED NULL,
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_teams_public (public_id),
            UNIQUE KEY uq_teams_invite (invite_code),
            UNIQUE KEY uq_teams_active_name (name, active_flag),
            KEY ix_teams_leader (leader_user_id),
            CONSTRAINT chk_team_size CHECK (size IN (2, 4)),
            CONSTRAINT fk_teams_leader FOREIGN KEY (leader_user_id) REFERENCES users(id)
        )$t",
        "CREATE TABLE team_members (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            team_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            role ENUM('leader','member') NOT NULL DEFAULT 'member',
            status ENUM('active','left','removed','team_deleted') NOT NULL DEFAULT 'active',
            active_flag TINYINT NULL DEFAULT 1,
            joined_at DATETIME(6) NOT NULL,
            left_at DATETIME(6) NULL,
            UNIQUE KEY uq_tm_active (team_id, user_id, active_flag),
            KEY ix_tm_user (user_id, status),
            CONSTRAINT fk_tm_team FOREIGN KEY (team_id) REFERENCES teams(id),
            CONSTRAINT fk_tm_user FOREIGN KEY (user_id) REFERENCES users(id)
        )$t",
        "CREATE TABLE team_join_requests (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            team_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
            pending_flag TINYINT NULL DEFAULT 1,
            decided_by BIGINT UNSIGNED NULL,
            decided_at DATETIME(6) NULL,
            created_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_tjr_pending (team_id, user_id, pending_flag),
            KEY ix_tjr_team (team_id, status),
            CONSTRAINT fk_tjr_team FOREIGN KEY (team_id) REFERENCES teams(id),
            CONSTRAINT fk_tjr_user FOREIGN KEY (user_id) REFERENCES users(id)
        )$t",
        "CREATE TABLE team_leave_requests (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            team_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
            pending_flag TINYINT NULL DEFAULT 1,
            decided_by BIGINT UNSIGNED NULL,
            decided_at DATETIME(6) NULL,
            created_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_tlr_pending (team_id, user_id, pending_flag),
            CONSTRAINT fk_tlr_team FOREIGN KEY (team_id) REFERENCES teams(id),
            CONSTRAINT fk_tlr_user FOREIGN KEY (user_id) REFERENCES users(id)
        )$t",
    ],
    'down' => [
        'DROP TABLE IF EXISTS team_leave_requests',
        'DROP TABLE IF EXISTS team_join_requests',
        'DROP TABLE IF EXISTS team_members',
        'DROP TABLE IF EXISTS teams',
    ],
];
