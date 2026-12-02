<?php

declare(strict_types=1);

return [
    'version' => 1,
    'name' => 'foundation',
    'sql' => [
        'CREATE TABLE users (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(64) NOT NULL,
            username_normalized VARCHAR(64) NOT NULL,
            display_name VARCHAR(191) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(32) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            password_changed_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_users_username_normalized (username_normalized),
            CONSTRAINT chk_users_role CHECK (role IN (\'admin\', \'technician\', \'viewer\'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE user_sessions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            session_id VARCHAR(128) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            user_agent VARCHAR(512) NOT NULL,
            created_at DATETIME NOT NULL,
            last_seen_at DATETIME NOT NULL,
            absolute_expires_at DATETIME NOT NULL,
            revoked_at DATETIME NULL,
            UNIQUE KEY uq_user_sessions_session_id (session_id),
            KEY idx_user_sessions_user_id (user_id),
            KEY idx_user_sessions_last_seen (last_seen_at),
            CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE settings (
            setting_key VARCHAR(191) NOT NULL PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE audit_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            actor_user_id INT UNSIGNED NULL,
            action VARCHAR(191) NOT NULL,
            target_type VARCHAR(64) NULL,
            target_id VARCHAR(64) NULL,
            ip_address VARCHAR(45) NULL,
            context_json TEXT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_audit_log_created_at (created_at),
            KEY idx_audit_log_actor (actor_user_id),
            CONSTRAINT fk_audit_log_actor FOREIGN KEY (actor_user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE login_attempts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            username_normalized VARCHAR(64) NULL,
            ip_address VARCHAR(45) NOT NULL,
            succeeded TINYINT(1) NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_login_attempts_ip_created (ip_address, created_at),
            KEY idx_login_attempts_user_created (username_normalized, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
