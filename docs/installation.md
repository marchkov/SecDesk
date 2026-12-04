# Installation (0.1.0-alpha.2)

For upgrading an existing alpha.1 install, see `docs/upgrade.md` instead of reinstalling.

## Prerequisites

- PHP **8.4 minimum** (CI and target deployment also exercise **PHP 8.5**)
- Extensions: `pdo`, `mbstring`, `openssl`, `json`
- Engine driver: `pdo_sqlite` and/or `pdo_mysql`
- Web server DocumentRoot = `public/` (Apache, PHP-FPM, or aaPanel-managed equivalents)
- HTTPS in production (`security.require_https` / `cookie_secure`); trusted reverse proxies only via explicit `security.trusted_proxies`

Primary deployment is private LAN/VPN with direct HTTPS (no public inbound Internet required). Typical stack for this release line: PHP 8.5 behind Apache/PHP-FPM (e.g. aaPanel), SQLite initially, DocumentRoot `public/`. See `docs/deployment.md`. A fresh AlmaLinux 10 VPS (Caddy, PHP-FPM 8.5, SQLite, SELinux enforcing, separate deploy and runtime users) is in [deployment-almalinux.md](deployment-almalinux.md). Install from the portable release ZIP. Do not clone the Git repository or run Composer on the server.

## Deploy from release package (aaPanel / Apache / PHP-FPM)

Distribution archives are built with portable forward-slash ZIP entry paths (`SecDesk-0.1.0-alpha.2/app/...`) so Linux `unzip` extracts a normal directory tree. Do not use Windows `Compress-Archive` for release assets.

1. Upload and extract `SecDesk-0.1.0-alpha.2.zip` into `/www/wwwroot/secdesk.marchkov.cz/` so that `public/` is the site DocumentRoot (not the repository parent).
2. Verify checksum against `SecDesk-0.1.0-alpha.2.zip.sha256`.
3. Set ownership/permissions for the PHP-FPM user (example `www`):

```bash
cd /www/wwwroot/secdesk.marchkov.cz
chown -R www:www .
find . -type d -exec chmod 750 {} \;
find . -type f -exec chmod 640 {} \;
chmod 750 bin
chmod 750 bin/generate-setup-token.php
chmod -R 770 storage
```

4. Confirm PHP 8.5, extensions (`pdo`, `pdo_sqlite`, `mbstring`, `openssl`, `json`), HTTPS vhost, DocumentRoot `.../public`.
5. Correct aaPanel `public/.user.ini` `open_basedir` to the application root (see `docs/deployment.md`); do not leave it limited to `public/` only.
6. Generate the setup token from the application root (CLI), then open `https://secdesk.marchkov.cz/install`.

## Bootstrap token

Installation is restricted by a setup token:

```bash
cd /www/wwwroot/secdesk.marchkov.cz
php bin/generate-setup-token.php
```

Open `/install`, paste the token, and complete the wizard. Use application URL `https://secdesk.marchkov.cz/`, SQLite under `storage/database/`, and keep the dark theme default unless changed. Installer progress is bound to the authorized setup session (not exposed before token validation). Administrator passwords are hashed immediately and never written to disk as plaintext. MariaDB passwords stay in the setup session until finalize/cancel.

HTTPS is required for the installer unless isolated local development explicitly sets `SECDESK_ALLOW_INSECURE_INSTALL=1`.

## Wizard steps

1. Welcome + setup token
2. PHP/extension checks
3. Directory permission checks
4. Database engine selection (SQLite default, MariaDB supported)
5. Database connection validation (SQLite probe does not create the target file; refuses non-empty targets; SQLite paths must stay under `storage/` outside `public/`)
6. Initial administrator (min password length 12, no defaults; password hashed before session persistence)
7. Language (cs default) / timezone (Europe/Prague for this deployment) / theme (dark default)
8. Summary → write config atomically, migrate schema, lock installer
9. Redirect to `/login`

After success, `storage/install/installed.lock` is written and the setup token is removed. `/install` redirects to login.

## Nessus batch uploads

The application default is 100 files per batch, 32 MiB per file. PHP still drops files beyond its own limits, so a 100-file batch needs at least:

```ini
max_file_uploads = 100
upload_max_filesize = 32M
post_max_size = 256M
```

Administration → Settings → Import cannot advertise a higher capacity than those PHP values. `post_max_size` must cover the whole batch, not one file.

## Transport security for setup secrets

HTTPS is required before the installer renders or processes any credential form, including the initial setup token. HTTP is allowed only when isolated local development explicitly enables `security.allow_insecure_install` or `SECDESK_ALLOW_INSECURE_INSTALL=1`.

Production `cookie_secure` / `require_https` are never derived solely from the application URL entered in the installer. Empty or HTTP URLs do not silently disable HTTPS enforcement; only the explicit insecure-local flag may relax those settings for development.

## Concurrency and recovery

- Concurrent installs are guarded by a stable `storage/install/install.lock` flock (the lock file is never unlinked while held).
- Interrupted installs: incomplete `config.php.tmp` may be removed; **existing database files are never deleted or overwritten automatically**.
- An orphan `config.php` without `installed.lock` is refused at finalize — inspect and repair manually before retrying.
- Already-installed systems refuse token regeneration and installer finalization.
- SQLite targets under `storage/` only; symbolic links are rejected; non-empty existing DB files are refused.

## MariaDB TLS

Remote MariaDB hosts require `ssl_ca` and `ssl_verify=true`. Certificate verification is always enabled for remote hosts, and SecDesk checks that TLS was actually negotiated (`Ssl_cipher`). Localhost/`127.0.0.1`/`::1` may omit TLS for development. PDO connection options are merged with `array_replace` so integer `PDO::ATTR_*` keys are preserved.
