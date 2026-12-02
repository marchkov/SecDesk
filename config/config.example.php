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
        'version' => '0.1.0-alpha.3',
    ],

    // Release updater (optional online; offline always available when packages are imported).
    'update' => [
        'channel' => 'alpha', // alpha | beta | stable
        'online_enabled' => false,
        'github_owner' => '',
        'github_repository' => '',
        // Never store tokens in config.php. Use env or a root-owned file outside the web tree.
        'github_token_env' => 'SECDESK_GITHUB_TOKEN',
        'github_token_file' => null,
        'public_key_path' => __DIR__ . '/keys/secdesk-release.pub',
        'allow_downgrade' => false,
        // Deploy-owned workspace (lock, journal, recovery, trusted staging). Must NOT be under storage/.
        // Own as the deploy identity; PHP-FPM must not write here. Prefer a dedicated least-privilege user.
        'privileged_root' => __DIR__ . '/../var/secdesk-update',
        'drain_seconds' => 15,
        // Linux: runtime_user is required for provision/apply containment (PHP-FPM pool user).
        'deploy_user' => null,   // e.g. 'secdesk-deploy'
        'runtime_user' => null,  // required on Linux, e.g. 'secdesk-www'
        // Absolute helper that runs tools/health-check.php as runtime_user (preferred; no sudo).
        // See resources/update/secdesk-health-runner.* and docs/updater.md.
        'health_check_runner' => null,
        // Optional: allow `sudo -n -u <runtime_user> -- <php> <health-check.php> …` when runner is unset.
        // Operators must constrain sudoers to that script path; never grant unrestricted sudo/php.
        'health_check_allow_sudo' => false,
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
        // Primary deployment is internal LAN/VPN with direct HTTPS — leave proxies empty.
        // Optional reverse proxy / Cloudflare: list peer IPv4/IPv6 addresses or CIDRs only.
        'trusted_proxies' => [
            // Cloudflare (optional): maintain from https://www.cloudflare.com/ips/
            // '173.245.48.0/20',
            // '2400:cb00::/32',
            // Generic LAN proxy example: '10.0.0.1',
        ],
        // HTTPS detection via forwarded proto. Leave empty for direct HTTPS / Cloudflare Full (strict)
        // where the origin already terminates TLS (REMOTE_ADDR HTTPS is enough).
        'trusted_proxy_headers' => [
            // 'X-Forwarded-Proto', // only when a trusted proxy terminates TLS in front of HTTP origin
        ],
        'client_ip' => [
            // Mutually exclusive profiles:
            // direct        — REMOTE_ADDR only (default; private LAN/VPN)
            // cloudflare    — CF-Connecting-IP only (never XFF/X-Real-IP); peer must be trusted
            // generic_proxy — X-Forwarded-For / X-Real-IP only (never CF-Connecting-IP)
            // mod_remoteip  — REMOTE_ADDR only after Apache already rewrote the client IP
            'profile' => 'direct',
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
