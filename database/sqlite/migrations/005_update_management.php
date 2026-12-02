<?php

declare(strict_types=1);

return [
    'version' => 5,
    'name' => 'update_management',
    'sql' => [
        'CREATE TABLE update_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            from_version TEXT NOT NULL,
            to_version TEXT NOT NULL,
            source TEXT NOT NULL,
            status TEXT NOT NULL,
            recovery_id TEXT NULL,
            context_json TEXT NULL,
            created_at TEXT NOT NULL
        )',
        'CREATE INDEX idx_update_runs_created ON update_runs (created_at)',
        'CREATE TABLE update_checks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            available_version TEXT NULL,
            source TEXT NOT NULL,
            channel TEXT NOT NULL,
            checked_at TEXT NOT NULL
        )',
    ],
];
