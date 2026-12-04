# Development notes (Phase 0)

## Licensing

SecDesk is released under the MIT License (`LICENSE`). Keep `THIRD_PARTY_NOTICES.md` accurate when adding bundled assets. Portable packages built with `bin/build-release-package.php` must include `LICENSE`.

## Requirements

- PHP 8.4+ (CI matrix: 8.4 and 8.5) with extensions: `pdo`, `mbstring`, `openssl`, `json`
- `ext-zip` required only when building distribution packages (`bin/build-release-package.php`)
- Database engine driver (choose one or both for local testing):
  - SQLite (default): `pdo_sqlite` (optional tooling: `sqlite3`)
  - MariaDB: `pdo_mysql` and a reachable MariaDB instance
- Composer 2.x

`ext-pdo` is mandatory. Individual PDO drivers are **not** Composer hard requirements so MariaDB-only and SQLite-only installs remain valid. `ConnectionFactory` validates that the driver for the selected `database.driver` is available at runtime. The future installer must repeat the same check before writing configuration.

## Setup

```bash
composer install
cp config/config.example.php config/config.php
```

Set `database.driver` to `sqlite` or `mariadb` and enable the matching PHP PDO extension.

## Web server configuration

- **DocumentRoot must point to `public/`.**
- Private application directories (`app/`, `config/`, `storage/`, `database/`, `tests/`, `bin/`, `vendor/`) must never be web-accessible.
- Apache `.htaccess` files under the repository root, `config/` and `storage/` use Apache 2.4 `Require all denied` as a **secondary** safety measure only. They are not a substitute for a correct DocumentRoot.
- Nginx does not use `.htaccess`. Configure `root` to `public/` and deny location access to private paths in the server block.

Example Nginx sketch:

```nginx
root /var/www/secdesk/public;
location / {
    try_files $uri /index.php?$query_string;
}
location ~ ^/(app|config|storage|database|tests|bin|vendor)/ {
    deny all;
    return 404;
}
```

## Quality commands

```bash
composer test
composer phpstan
composer cs
```

## Release packaging

Build a portable distribution ZIP (forward-slash entry paths, suitable for Linux `unzip`):

```bash
php bin/build-release-package.php
# or: php bin/build-release-package.php 0.1.0-alpha.1 dist
```

The script:
- installs production Composer dependencies (`--no-dev --optimize-autoloader`)
- includes runtime app files, local frontend assets, migrations, installer, `config.example.php`, docs
- preserves hidden files such as `storage/.htaccess` and empty `storage/*` directories
- excludes `.git`, tests, CI config, local `config.php`, databases, logs, setup tokens, credentials, temp files, and the packaging script itself
- writes `dist/SecDesk-<version>.zip` and `dist/SecDesk-<version>.zip.sha256`
- fails if any ZIP entry contains a backslash

GitHub Actions workflow `.github/workflows/release-package.yml` rebuilds the package on Linux, verifies SHA-256, rejects backslash entries, extracts with `unzip`, and checks PHP autoload + `bin/generate-setup-token.php`.

MariaDB parity tests (optional locally, **required in CI**):

```bash
export SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS=1
export SECDESK_ALLOW_INSECURE_INSTALL=1   # HTTP installer tests only
export SECDESK_MARIADB_HOST=127.0.0.1
export SECDESK_MARIADB_PORT=3306
export SECDESK_MARIADB_DATABASE=secdesk_test
export SECDESK_MARIADB_USER=secdesk_test
export SECDESK_MARIADB_PASSWORD=secdesk_test
composer test
```

Destructive MariaDB tests are centralized in `tests/Support/DestructiveMariadb.php`:
- require `SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS=1`
- database name must match `^secdesk_(test|ci)(_[a-z0-9]+)?$` (plain `secdesk` is rejected)
- username must be a dedicated `secdesk_test` / `secdesk_ci` account
- refuse unexpected non-Foundation tables before DROP

Locally, MariaDB tests are skipped when those variables are unset. In CI (`GITHUB_ACTIONS`/`CI`) or when `SECDESK_REQUIRE_MARIADB=1`, missing MariaDB configuration fails the suite instead of skipping.

## Storage and Git protection

`storage/` uses deny-by-default Git ignore rules. Only `.htaccess` and directory `.gitkeep` placeholders are tracked. Runtime databases, uploads, backups, logs and future nested paths stay untracked automatically.

Do not commit scanner reports, real infrastructure identifiers, credentials, backups, logs or integration dumps. Only synthetic fixtures under `tests/fixtures/` may be committed.

## CI secret scan limitations

The GitHub Actions “basic secret scan” is a shallow `git grep` heuristic for private-key markers, AWS-like access key prefixes and long password assignments. It can false-positive on documentation and will miss obfuscated secrets, binary blobs, short tokens, cloud session cookies and many credential formats. It does **not** replace private review, dependency auditing or a dedicated secret-scanning product before release.
