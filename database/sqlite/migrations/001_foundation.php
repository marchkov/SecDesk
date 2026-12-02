<?php

declare(strict_types=1);

return [
    'version' => 1,
    'name' => 'foundation',
    'sql' => [
        'CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL,
            username_normalized TEXT NOT NULL,
            display_name TEXT NOT NULL,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL CHECK (role IN (\'admin\', \'technician\', \'viewer\')),
            is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
            password_changed_at TEXT NOT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            UNIQUE (username_normalized)
        )',
        'CREATE TABLE user_sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            session_id TEXT NOT NULL,
            ip_address TEXT NOT NULL,
            user_agent TEXT NOT NULL,
            created_at TEXT NOT NULL,
            last_seen_at TEXT NOT NULL,
            absolute_expires_at TEXT NOT NULL,
            revoked_at TEXT NULL,
            UNIQUE (session_id),
            FOREIGN KEY (user_id) REFERENCES users(id)
        )',
        'CREATE INDEX idx_user_sessions_user_id ON user_sessions(user_id)',
        'CREATE INDEX idx_user_sessions_last_seen ON user_sessions(last_seen_at)',
        'CREATE TABLE settings (
            setting_key TEXT NOT NULL PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )',
        'CREATE TABLE audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            actor_user_id INTEGER NULL,
            action TEXT NOT NULL,
            target_type TEXT NULL,
            target_id TEXT NULL,
            ip_address TEXT NULL,
            context_json TEXT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY (actor_user_id) REFERENCES users(id)
        )',
        'CREATE INDEX idx_audit_log_created_at ON audit_log(created_at)',
        'CREATE INDEX idx_audit_log_actor ON audit_log(actor_user_id)',
        'CREATE TABLE login_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username_normalized TEXT NULL,
            ip_address TEXT NOT NULL,
            succeeded INTEGER NOT NULL CHECK (succeeded IN (0, 1)),
            created_at TEXT NOT NULL
        )',
        'CREATE INDEX idx_login_attempts_ip_created ON login_attempts(ip_address, created_at)',
        'CREATE INDEX idx_login_attempts_user_created ON login_attempts(username_normalized, created_at)',
    ],
];
