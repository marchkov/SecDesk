# SecDesk

Security Management Workspace — lightweight self-hosted vulnerability management, asset/software inventory and remediation tracking. Nessus first, Wazuh later. PHP 8.4, PDO, SQLite default / MariaDB alternative. CZ/EN, dark/light, local assets. Private development; no real infrastructure data in Git.

Read [CONTEXT.md](CONTEXT.md), [AGENTS.md](AGENTS.md), [ROADMAP.md](ROADMAP.md), [STATUS.md](STATUS.md), [ARCHITECTURE.md](ARCHITECTURE.md), [REQUIREMENTS.md](REQUIREMENTS.md), [DATABASE.md](DATABASE.md), [SECURITY.md](SECURITY.md), [CHANGELOG.md](CHANGELOG.md), [development](docs/development.md), [Nessus](docs/integrations/nessus.md), [Wazuh](docs/integrations/wazuh.md).

## Current state

Phase 0 project foundation is under review (PR #1): Composer/PSR-4 skeleton, dual-database migration folders, CI, and ConnectionFactory parity smoke tests. Installer, authentication, Nessus import and Wazuh integration are not implemented yet. Serve only `public/` as DocumentRoot.

## Quick start (developers)

```bash
composer install
cp config/config.example.php config/config.php
composer test
composer phpstan
composer cs
```

Serve only the `public/` directory from Apache or Nginx. Keep `config/`, `storage/`, `app/` and `database/` outside the document root.
