<?php

declare(strict_types=1);

return [
    'version' => 5,
    'name' => 'update_management',
    'sql' => [
        'CREATE TABLE update_runs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            from_version VARCHAR(64) NOT NULL,
            to_version VARCHAR(64) NOT NULL,
            source VARCHAR(32) NOT NULL,
            status VARCHAR(32) NOT NULL,
            recovery_id VARCHAR(128) NULL,
            context_json JSON NULL,
            created_at DATETIME(6) NOT NULL,
            INDEX idx_update_runs_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE update_checks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            available_version VARCHAR(64) NULL,
            source VARCHAR(32) NOT NULL,
            channel VARCHAR(16) NOT NULL,
            checked_at DATETIME(6) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
