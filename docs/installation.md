# Installation (0.1.0-alpha.1)

## Prerequisites

- PHP 8.4+
- Extensions: `pdo`, `mbstring`, `openssl`, `json`
- Engine driver: `pdo_sqlite` and/or `pdo_mysql`
- Web server DocumentRoot = `public/`

## Bootstrap token

Installation is restricted by a setup token:

```bash
php bin/generate-setup-token.php
```

Open `/install`, paste the token, and complete the wizard.

## Wizard steps

1. Welcome + setup token
2. PHP/extension checks
3. Directory permission checks
4. Database engine selection (SQLite default, MariaDB supported)
5. Database connection validation (refuses non-empty targets)
6. Initial administrator (min password length 12, no defaults)
7. Language (cs default) / timezone / theme (dark default)
8. Summary → write config atomically, migrate schema, lock installer
9. Redirect to `/login`

After success, `storage/install/installed.lock` is written and the setup token is removed. `/install` redirects to login.

## Recovery

Interrupted installs can be resumed from saved `storage/install/state.json`. Concurrency is guarded by `storage/install/install.lock`. Already-installed systems refuse token regeneration and installer finalization.
