# Development notes (Phase 0)

## Requirements

- PHP 8.4 with extensions: `pdo`, `pdo_sqlite`, `mbstring`, `openssl`, `json`
- Optional for MariaDB testing: `pdo_mysql` and a reachable MariaDB instance
- Composer 2.x

## Setup

```bash
composer install
cp config/config.example.php config/config.php
```

Point the web server document root to `public/`. Do not expose `app/`, `config/`, `storage/`, or `database/`.

## Quality commands

```bash
composer test
composer phpstan
composer cs
```

MariaDB smoke test (optional locally, enabled in CI):

```bash
export SECDESK_MARIADB_DSN='mysql:host=127.0.0.1;port=3306;dbname=secdesk_test;charset=utf8mb4'
export SECDESK_MARIADB_USER=secdesk
export SECDESK_MARIADB_PASSWORD=secdesk
vendor/bin/phpunit --group mariadb
```

## Fixtures

Use only synthetic data under `tests/fixtures/`. Never commit real Nessus reports, credentials, or infrastructure identifiers.
