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
        'theme' => 'dark',
        'version' => '0.1.0-alpha.2',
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
            'ssl_ca' => null,
            'ssl_cert' => null,
            'ssl_key' => null,
            'ssl_verify' => true,
        ],
    ],

    'security' => [
        'session_name' => 'secdesk_session',
        'csrf_token_key' => '_csrf',
        'cookie_secure' => true,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'require_https' => true,
        // Local HTTP installer only when explicitly enabled (never in production).
        'allow_insecure_install' => false,
        // Explicit reverse-proxy trust only (IPv4/IPv6 addresses or CIDR). Empty = ignore forwarded client headers.
        'trusted_proxies' => [
            // Cloudflare edge examples (maintain from https://www.cloudflare.com/ips/ ):
            // '173.245.48.0/20',
            // '2400:cb00::/32',
            // Or LAN reverse proxy: '10.0.0.1',
        ],
        // Used only when REMOTE_ADDR is trusted — for HTTPS detection (not client IP).
        'trusted_proxy_headers' => ['X-Forwarded-Proto'],
        'client_ip' => [
            // forwarded = trust CF-Connecting-IP / X-Forwarded-For when peer is trusted
            // remote_addr = use REMOTE_ADDR only (Apache mod_remoteip already rewrote the client IP)
            'source' => 'forwarded',
            'headers' => ['CF-Connecting-IP', 'X-Forwarded-For'],
        ],
        // Independent of proxy resolution: bind session to resolved client IP when true.
        'session_bind_ip' => true,
        'session_bind_user_agent' => true,
        'idle_timeout_seconds' => 1800,
        'absolute_timeout_seconds' => 28800,
        'login_rate_window_seconds' => 900,
        'login_rate_max_attempts' => 5,
        'password_min_length' => 12,
    ],

    'paths' => [
        'storage' => __DIR__ . '/../storage',
        'uploads' => __DIR__ . '/../storage/uploads',
        'backups' => __DIR__ . '/../storage/backups',
        'logs' => __DIR__ . '/../storage/logs',
        'install' => __DIR__ . '/../storage/install',
    ],
];
