# Deployment

Minimum PHP version is **8.4**. Target deployment for this environment is **PHP 8.5** with Apache / PHP-FPM (including aaPanel), SQLite initially, HTTPS, and DocumentRoot `public/`. Application URL example: `https://secdesk.marchkov.cz/`.

## Apache

```apache
<VirtualHost *:443>
    ServerName secdesk.marchkov.cz
    DocumentRoot /www/wwwroot/secdesk/public

    <Directory /www/wwwroot/secdesk/public>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

DocumentRoot **must** be `public/`. Repository-root / `config/` / `storage/` `.htaccess` denies are secondary only. On aaPanel, point the site root at `public/` (not the repository root) and use the PHP 8.5 FPM pool.

### Apache + Cloudflare (recommended for this host)

Cloudflare terminates TLS (Full strict) and connects to origin Apache/PHP-FPM. SecDesk must treat Cloudflare edge addresses as trusted proxies and read `CF-Connecting-IP`.

In `config/config.php`:

```php
'trusted_proxies' => [
    // Paste current Cloudflare IP ranges (IPv4 + IPv6 CIDRs) from https://www.cloudflare.com/ips/
],
'trusted_proxy_headers' => ['X-Forwarded-Proto'],
'client_ip' => [
    'source' => 'forwarded',
    'headers' => ['CF-Connecting-IP', 'X-Forwarded-For'],
],
'session_bind_ip' => true, // keep enabled; binding uses the resolved client IP, not the CF edge IP
```

Without `trusted_proxies`, SecDesk ignores forwarded headers and binds sessions to alternating Cloudflare `REMOTE_ADDR` values, which forces intermittent logouts.

### Apache mod_remoteip

If Apache already rewrites `REMOTE_ADDR` to the real client (for example with `RemoteIPHeader CF-Connecting-IP` and `RemoteIPTrustedProxy` lists), disable SecDesk header processing to avoid double-parsing:

```php
'client_ip' => [
    'source' => 'remote_addr',
],
```

Keep `trusted_proxies` populated only if you still need `X-Forwarded-Proto` HTTPS detection through a proxy that does **not** set HTTPS on the origin connection.

## Nginx

```nginx
server {
    listen 443 ssl;
    server_name secdesk.marchkov.cz;
    root /www/wwwroot/secdesk/public;
    index index.php;

    location / {
        try_files $uri /index.php?$query_string;
    }

    location ~ ^/(app|config|storage|database|tests|bin|vendor|lang)/ {
        deny all;
        return 404;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
    }
}
```

When Nginx sits behind Cloudflare, either:

1. Pass `CF-Connecting-IP` through and configure SecDesk `trusted_proxies` + `client_ip.source=forwarded`, or
2. Use `real_ip_header CF-Connecting-IP;` / `set_real_ip_from` for Cloudflare ranges and set SecDesk `client_ip.source=remote_addr`.

## Direct connections (no reverse proxy)

Leave `trusted_proxies` empty. SecDesk uses `REMOTE_ADDR` only and ignores `CF-Connecting-IP` / `X-Forwarded-For` spoofing attempts.

```php
'trusted_proxies' => [],
'client_ip' => [
    'source' => 'forwarded', // harmless when trusted_proxies is empty
],
```

## Maintaining Cloudflare trusted IP ranges

Cloudflare publishes current edge ranges at https://www.cloudflare.com/ips/ (IPv4 and IPv6).

Operational checklist:

1. Periodically download both lists (or use Cloudflare’s API).
2. Replace `security.trusted_proxies` CIDR entries in `config/config.php` on each origin.
3. Reload PHP-FPM / Apache only if your process caches config files; SecDesk reads `config.php` per request.
4. Never trust forwarded headers from the public Internet — only addresses/CIDRs that are actually Cloudflare (or your own reverse proxy).
5. After updating ranges, confirm audit log `ip_address` shows end-user IPs (not `172.69.x.x` edge addresses) and that navigating while authenticated no longer redirects to `/login`.

Optional automation ideas (not shipped): a maintenance script that fetches Cloudflare ranges and rewrites `trusted_proxies` with validation — track under release/updater work, do not paste unverified ranges from chat history into production.

## Session IP binding

`security.session_bind_ip` is independent of proxy configuration:

- `true` (default): session is bound to the **resolved client IP**. Safe behind Cloudflare when proxies are trusted correctly.
- `false`: allows client IP changes without revoking the session (weaker; use only for diagnosis).

Session invalidations emit `auth.session_invalidated` audit events with a reason code (`ip_mismatch`, `ua_mismatch`, `idle_timeout`, …). Raw session IDs and tokens are never logged.

## Production notes

- Force HTTPS; keep `security.cookie_secure=true` and `security.require_https=true` (fail closed — no silent cookie Secure downgrade)
- Set `app.url` to the public HTTPS origin (e.g. `https://secdesk.marchkov.cz/`)
- Trusted reverse proxies only via explicit `security.trusted_proxies` (CIDR supported)
- Keep `app.debug=false`
- Restrict filesystem permissions on `config/config.php` and `storage/`
- Back up before schema upgrades
- PHP 8.5: MariaDB TLS options use `Pdo\Mysql::ATTR_*` (legacy `PDO::MYSQL_ATTR_*` constants are deprecated)

## Migration recovery

- Applied migration checksums are verified on every migrate; mismatches refuse to continue
- SQLite migrations run in a transaction and roll back on failure (not recorded as applied)
- MariaDB DDL may partially apply before failure; the version is **not** recorded — repair the schema manually, then retry
- Never delete production databases to “unstick” a failed migration
- Document the failed version, statements executed, and remediation before re-running `applyPending`
