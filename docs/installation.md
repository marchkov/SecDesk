# Installation (0.1.0-alpha.1)

## Prerequisites

- PHP **8.4 minimum** (CI and target deployment also exercise **PHP 8.5**)
- Extensions: `pdo`, `mbstring`, `openssl`, `json`
- Engine driver: `pdo_sqlite` and/or `pdo_mysql`
- Web server DocumentRoot = `public/` (Apache, PHP-FPM, or aaPanel-managed equivalents)
- HTTPS in production (`security.require_https` / `cookie_secure`); trusted reverse proxies only via explicit `security.trusted_proxies`

Typical production target for this release line: PHP 8.5 behind Apache/PHP-FPM (e.g. aaPanel), SQLite initially, HTTPS, DocumentRoot `public/`.

## Bootstrap token

Installation is restricted by a setup token:

```bash
php bin/generate-setup-token.php
```

Open `/install`, paste the token, and complete the wizard. Installer progress is bound to the authorized setup session (not exposed before token validation). Administrator passwords are hashed immediately and never written to disk as plaintext. MariaDB passwords stay in the setup session until finalize/cancel.

## Wizard steps

1. Welcome + setup token
2. PHP/extension checks
3. Directory permission checks
4. Database engine selection (SQLite default, MariaDB supported)
5. Database connection validation (SQLite probe does not create the target file; refuses non-empty targets; SQLite paths must stay under `storage/` outside `public/`)
6. Initial administrator (min password length 12, no defaults; password hashed before session persistence)
7. Language (cs default) / timezone / theme (dark default)
8. Summary → write config atomically, migrate schema, lock installer
9. Redirect to `/login`

After success, `storage/install/installed.lock` is written and the setup token is removed. `/install` redirects to login.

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
