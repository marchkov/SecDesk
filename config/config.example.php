<?php

/**
 * SecDesk configuration template.
 *
 * Copy to config/config.php and adjust for the local environment.
 * Never commit config.php, credentials, or production data.
 */

declare(strict_types=1);

return [
    'app' => [
        'name' => 'SecDesk',
        'env' => 'local',
        'debug' => false,
        'url' => 'https://secdesk.example.local',
        'timezone' => 'UTC',
        'locale' => 'cs',
    ],

    'database' => [
        // Supported drivers: sqlite | mariadb
        // Enable only the matching PDO extension (pdo_sqlite or pdo_mysql).
        'driver' => 'sqlite',
        'sqlite' => [
            'path' => __DIR__ . '/../storage/database/secdesk.sqlite',
        ],
        'mariadb' => [
            'host' => '127.0.0.1',
            'port' => 3306,
            'database' => 'secdesk',
            'username' => 'secdesk',
            'password' => '',
            'charset' => 'utf8mb4',
        ],
    ],

    'security' => [
        'session_name' => 'secdesk_session',
        'csrf_token_key' => '_csrf',
        'cookie_secure' => true,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
    ],

    'paths' => [
        'storage' => __DIR__ . '/../storage',
        'uploads' => __DIR__ . '/../storage/uploads',
        'backups' => __DIR__ . '/../storage/backups',
        'logs' => __DIR__ . '/../storage/logs',
    ],
];
