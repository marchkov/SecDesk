<?php

declare(strict_types=1);

/**
 * Force binary collation on username_normalized so accented Czech usernames
 * compare identically to SQLite (no accent-insensitive unicode_ci collapsing).
 */
return [
    'version' => 4,
    'name' => 'username_binary_parity',
    'sql' => [
        'ALTER TABLE users
            MODIFY username_normalized VARCHAR(64)
            CHARACTER SET utf8mb4
            COLLATE utf8mb4_bin
            NOT NULL',
    ],
];
