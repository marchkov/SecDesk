<?php

declare(strict_types=1);

/**
 * Logical parity with MariaDB utf8mb4_bin username_normalized.
 * SQLite TEXT is already binary-comparable for Unicode code points.
 */
return [
    'version' => 4,
    'name' => 'username_binary_parity',
    'sql' => [
        'CREATE INDEX IF NOT EXISTS idx_users_username_normalized ON users (username_normalized)',
    ],
];
