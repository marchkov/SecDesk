# SecDesk

Security Management Workspace — lightweight self-hosted vulnerability management, asset/software inventory and remediation tracking. Nessus first, Wazuh later. PHP 8.4+ (tested on 8.4 and 8.5), PDO, SQLite default / MariaDB alternative. CZ/EN, dark/light, local assets. Private development; no real infrastructure data in Git.

Read [CONTEXT.md](CONTEXT.md), [AGENTS.md](AGENTS.md), [ROADMAP.md](ROADMAP.md), [STATUS.md](STATUS.md), [ARCHITECTURE.md](ARCHITECTURE.md), [REQUIREMENTS.md](REQUIREMENTS.md), [DATABASE.md](DATABASE.md), [SECURITY.md](SECURITY.md), [CHANGELOG.md](CHANGELOG.md), [installation](docs/installation.md), [authentication](docs/authentication.md), [deployment](docs/deployment.md), [development](docs/development.md), [Nessus](docs/integrations/nessus.md), [Wazuh](docs/integrations/wazuh.md).

## Current state

Phase 0 accepted. **0.1.0-alpha.1 Foundation** is implemented on `feature/installer-auth-foundation` (installer, local auth/RBAC, paired migrations, cs/en, themes). Nessus import and Wazuh are not implemented yet. Milestone 0.1.0 is not accepted until technical review and owner testing.

## Quick start (developers)

```bash
composer install
php bin/generate-setup-token.php
# Point DocumentRoot to public/, open /install, finish wizard
composer test
composer phpstan
composer cs
```

Serve only the `public/` directory from Apache or Nginx. Keep `config/`, `storage/`, `app/` and `database/` outside the document root.
