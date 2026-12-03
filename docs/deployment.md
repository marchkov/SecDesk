# Deployment

SecDesk is a **private corporate** application. Primary deployment is internal LAN / VPN with **direct HTTPS**. Public inbound Internet access is not required. Reverse proxies and Cloudflare remain optional. No CDN, no telemetry, and no mandatory Internet connectivity during normal operation. Never send vulnerability, inventory or infrastructure data to external services.

Minimum PHP version is **8.4**. Target stack for this environment: **PHP 8.5** with Apache / PHP-FPM (including aaPanel), SQLite initially, HTTPS, DocumentRoot `public/`. Application URL example (internal): `https://secdesk.example.internal/`.

Clean install on AlmaLinux 10 with Caddy, PHP-FPM 8.5, SQLite, SELinux enforcing, and separate deploy/runtime identities: [deployment-almalinux.md](deployment-almalinux.md). That procedure uses the portable release ZIP only (no Git checkout, no Composer on the server).

## Primary scenario: direct HTTPS (LAN / VPN)

Point DocumentRoot at `public/`. Terminate TLS on Apache or the PHP-FPM fronting web server. Internal CA certificates are supported for origin HTTPS.

```php
'trusted_proxies' => [],
'trusted_proxy_headers' => [],
'client_ip' => [
    'profile' => 'direct', // REMOTE_ADDR only
],
'session_bind_ip' => true,
```

With `profile=direct` (default), SecDesk ignores `CF-Connecting-IP` / `X-Forwarded-For` spoofing attempts.

### Apache

```apache
<VirtualHost *:443>
    ServerName secdesk.example.internal
    DocumentRoot /www/wwwroot/secdesk/public

    SSLEngine on
    # Internal CA / organization certificates as required by your PKI
    # SSLCertificateFile ...
    # SSLCertificateKeyFile ...
    # SSLCACertificateFile ...

    <Directory /www/wwwroot/secdesk/public>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

DocumentRoot **must** be `public/`. Repository-root / `config/` / `storage/` `.htaccess` denies are secondary only. On aaPanel, point the site root at `public/` (not the repository root) and use the PHP 8.5 FPM pool.

### aaPanel `public/.user.ini` and `open_basedir`

aaPanel commonly writes `public/.user.ini` when the site DocumentRoot is `public/`. A default value limited to the DocumentRoot alone breaks SecDesk, because PHP must read `../config`, `../storage`, `../vendor`, `../app`, and `../lang`:

```ini
; Broken — application root is unreachable
open_basedir=/www/wwwroot/secdesk/public/:/tmp/
```

Correct `open_basedir` to the **application root** (parent of `public/`), keeping `/tmp/` (and any required PHP session path):

```ini
; Correct — allow the SecDesk application tree
open_basedir=/www/wwwroot/secdesk/:/tmp/
```

Notes:

- Keep `public/.user.ini` under operator control. Release packages and upgrades must **not** overwrite host `.user.ini` files.
- After changing `.user.ini`, reload PHP-FPM (aaPanel → PHP → reload, or `systemctl reload php-fpm`).
- Confirm login and `/admin/database` work; `open_basedir` failures often surface as blank pages or failed includes.

### Nginx

```nginx
server {
    listen 443 ssl;
    server_name secdesk.example.internal;
    root /www/wwwroot/secdesk/public;
    index index.php;

    # ssl_certificate / ssl_certificate_key / ssl_trusted_certificate for internal CA as needed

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

## Optional: reverse proxy (generic)

Only when an internal reverse proxy sits in front of SecDesk and rewrites client identity via `X-Forwarded-For` or `X-Real-IP` (never Cloudflare headers on this profile):

```php
'trusted_proxies' => [
    '10.0.0.1', // exact peer or CIDR of the reverse proxy
],
'trusted_proxy_headers' => [
    // 'X-Forwarded-Proto', // only if the proxy terminates TLS in front of an HTTP origin
],
'client_ip' => [
    'profile' => 'generic_proxy',
],
```

### Forwarded header overwrite rules

Proxies differ in whether they **overwrite** or **append** client headers. SecDesk assumes:

| Header | Typical proxy behaviour | SecDesk behaviour |
| --- | --- | --- |
| `X-Real-IP` | Immediate proxy **overwrites** with a single client IP | Accepted only as a single IP (no commas). Used by `generic_proxy` only when XFF did not yield a client. |
| `X-Forwarded-For` | May be overwritten or appended | Walked right-to-left; empty/malformed hops fail closed; trusted hops skipped. Preferred over `X-Real-IP` when both are present. |
| `X-Forwarded-Proto` | Immediate proxy **overwrites** with `http` / `https` | Used only when listed in `trusted_proxy_headers` **and** `REMOTE_ADDR` is a trusted proxy. First comma-separated token is evaluated. Leave empty for direct HTTPS / Cloudflare Full (strict) with TLS on origin. |
| `CF-Connecting-IP` | Cloudflare edge **overwrites** with the client IP | Used only by the `cloudflare` profile; never by `generic_proxy` / `direct` / `mod_remoteip`. Must be a single IP. |

Never enable `trusted_proxy_headers` unless a trusted peer truly terminates TLS in front of an HTTP origin. Spoofed proto/IP headers from untrusted clients are ignored when `REMOTE_ADDR` is not in `trusted_proxies`.

## Optional: Cloudflare

Cloudflare is **not** required. When used, Cloudflare terminates TLS (often Full strict) and connects to origin Apache/PHP-FPM. SecDesk must treat Cloudflare edge addresses as trusted peers and use the `cloudflare` profile (`CF-Connecting-IP` only — never XFF on this profile).

```php
'trusted_proxies' => [
    // Paste current Cloudflare IP ranges (IPv4 + IPv6 CIDRs) from https://www.cloudflare.com/ips/
],
'trusted_proxy_headers' => [
    // Leave empty for Full (strict) when origin already terminates HTTPS.
    // 'X-Forwarded-Proto', // only if TLS ends upstream of an HTTP origin
],
'client_ip' => [
    'profile' => 'cloudflare',
],
'session_bind_ip' => true, // binds to resolved client IP, not rotating CF edge REMOTE_ADDR
```

Without `trusted_proxies`, SecDesk ignores forwarded headers and binds sessions to alternating Cloudflare `REMOTE_ADDR` values, which forces intermittent logouts.

When Nginx sits behind Cloudflare, either:

1. Pass `CF-Connecting-IP` through and configure SecDesk `trusted_proxies` + `client_ip.profile=cloudflare`, or
2. Use `real_ip_header CF-Connecting-IP;` / `set_real_ip_from` for Cloudflare ranges and set SecDesk `client_ip.profile=mod_remoteip`.

### Maintaining Cloudflare trusted IP ranges (optional path only)

Cloudflare publishes current edge ranges at https://www.cloudflare.com/ips/ (IPv4 and IPv6).

1. Periodically download both lists (or use Cloudflare’s API).
2. Replace `security.trusted_proxies` CIDR entries in `config/config.php` on each origin.
3. Reload PHP-FPM / Apache only if your process caches config files; SecDesk reads `config.php` per request.
4. Never trust forwarded headers from the public Internet — only addresses/CIDRs that are actually Cloudflare (or your own reverse proxy).
5. After updating ranges, confirm audit log `ip_address` shows end-user IPs (not edge addresses) and that navigating while authenticated no longer redirects to `/login`.

Optional automation ideas (not shipped): a maintenance script that fetches Cloudflare ranges and rewrites `trusted_proxies` with validation — track under release/updater work; do not paste unverified ranges from chat history into production.

## Optional: Apache mod_remoteip

If Apache already rewrites `REMOTE_ADDR` to the real client (for example with `RemoteIPHeader CF-Connecting-IP` and `RemoteIPTrustedProxy` lists), use the dedicated profile so SecDesk does not double-parse headers:

```php
'trusted_proxies' => [],
'trusted_proxy_headers' => [],
'client_ip' => [
    'profile' => 'mod_remoteip',
],
```

With `mod_remoteip`, PHP already sees the end-client in `REMOTE_ADDR`. Do **not** combine this profile with SecDesk forwarded-header processing, and do **not** rely on `trusted_proxies` + `X-Forwarded-Proto` for HTTPS detection: after rewrite, `REMOTE_ADDR` is no longer the proxy peer, so proto trust via proxy lists does not apply. Prefer terminating TLS on the origin (or ensuring Apache/PHP already observes HTTPS) so direct HTTPS detection works.

## Client IP profiles (mutually exclusive)

| Profile | Uses | Never uses |
| --- | --- | --- |
| `direct` (default) | `REMOTE_ADDR` | All forwarded headers |
| `cloudflare` | `CF-Connecting-IP` from trusted peer | XFF / X-Real-IP |
| `generic_proxy` | Sanitized XFF / X-Real-IP from trusted peer | CF-Connecting-IP |
| `mod_remoteip` | Rewritten `REMOTE_ADDR` | Forwarded headers (already applied by Apache) |

Legacy keys `client_ip.source` / `client_ip.headers` remain readable for one release for migration only; new installs must use `profile`.

## Session IP binding

`security.session_bind_ip` is independent of proxy configuration:

- `true` (default): session is bound to the **resolved client IP**.
- `false`: allows client IP changes without revoking the session (weaker; diagnosis only).

Session invalidations emit `auth.session_invalidated` audit events with a reason code (`ip_mismatch`, `ua_mismatch`, `idle_timeout`, …). Raw session IDs and tokens are never logged.

## MariaDB TLS and internal CA

For remote MariaDB, configure TLS verification including organization CA when required:

```php
'database' => [
    'driver' => 'mariadb',
    // ...
    'ssl_ca' => '/path/to/internal-ca.pem',
],
```

Certificate verification for remote databases fails closed. See `SECURITY.md`.

## Updates (online and offline)

See `docs/updater.md`. Summary:

1. Online (optional): private GitHub Releases via read-only token env/file.
2. Offline: import signed bundles (ZIP + `manifest.json` + `.sig`) with no Internet.
3. Admin → Updates prepares into the web inbox; `php bin/update.php apply --plan=...` installs as the **deploy** user (not PHP-FPM, prefer non-root).
4. Provision `config/keys/secdesk-release.pub` independently of packages.
5. Own `var/secdesk-update` (`update.privileged_root`) as the deploy user (`0750`); PHP-FPM must not write it. On AlmaLinux set that value to the absolute path `/opt/secdesk/var/secdesk-update` with no `..` segment. Set `update.runtime_user` to the PHP-FPM pool user. Ancestors must not be writable by that user (aaPanel `/www/wwwroot` owned by `www` is unsafe for the updater — place the app under a deploy/root-owned path such as `/opt/secdesk`; do not bulk-chmod shared panel directories).
6. Install narrowly scoped health-check sudoers (`resources/update/secdesk-health-sudoers.almalinux.example`) and set `update.health_check_allow_sudo` + absolute `update.health_check_php`. The example allows the exact readiness command and the version-plus-schema verification command. Do not grant deploy unrestricted sudo, do not use a trailing argument wildcard, and do not install generic setuid helpers.
7. Keep PHP session files under `storage/sessions` (or another ephemeral path). Deploy does not need to read them; the updater excludes them from recovery archives. Ensure persistent uploads remain group-readable by deploy (`0660` deploy:runtime).
8. Confirm `var/secdesk-update/recovery` is `0700` deploy-owned after provision/apply (runtime must not read dumps).
9. After apply, reload PHP-FPM / reset OPcache so workers load new code.

Update channels must not upload vulnerability, inventory or infrastructure data. Normal day-to-day operation must not require outbound Internet.

## Production notes

- Force HTTPS; keep `security.cookie_secure=true` and `security.require_https=true` (fail closed — no silent cookie Secure downgrade)
- Set `app.url` to the organization HTTPS origin (internal hostname is expected)
- Trusted reverse proxies only via explicit `security.trusted_proxies` (CIDR supported)
- Keep `app.debug=false`
- Restrict filesystem permissions on `config/config.php` and `storage/`
- Back up before schema upgrades
- PHP 8.5: MariaDB TLS options use `Pdo\Mysql::ATTR_*` (legacy `PDO::MYSQL_ATTR_*` constants are deprecated)
- No CDN assets; no telemetry endpoints

## Migration recovery

- Applied migration checksums are verified on every migrate; mismatches refuse to continue
- SQLite migrations run in a transaction and roll back on failure (not recorded as applied)
- MariaDB DDL may partially apply before failure; the version is **not** recorded — repair the schema manually, then retry
- Never delete production databases to “unstick” a failed migration
- Document the failed version, statements executed, and remediation before re-running `applyPending`
