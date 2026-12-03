# SecDesk

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

Security Management Workspace — lightweight self-hosted vulnerability management, asset/software inventory and remediation tracking. Nessus first, Wazuh later. PHP 8.4+ (tested on 8.4 and 8.5), PDO, SQLite default / MariaDB alternative. CZ/EN, dark/light, local assets. No real infrastructure data in Git.

## License

SecDesk is released under the [MIT License](LICENSE). Copyright (c) 2026 Denis Marchkov.

Third-party notices for bundled assets and development tools are in [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).

Read [CONTEXT.md](CONTEXT.md), [AGENTS.md](AGENTS.md), [ROADMAP.md](ROADMAP.md), [STATUS.md](STATUS.md), [ARCHITECTURE.md](ARCHITECTURE.md), [REQUIREMENTS.md](REQUIREMENTS.md), [DATABASE.md](DATABASE.md), [SECURITY.md](SECURITY.md), [CHANGELOG.md](CHANGELOG.md), [installation](docs/installation.md), [authentication](docs/authentication.md), [deployment](docs/deployment.md), [development](docs/development.md), [Nessus](docs/integrations/nessus.md), [Wazuh](docs/integrations/wazuh.md).

## Current state

Phase 0 accepted. **0.1.0-alpha.2** and **0.1.0-alpha.3** are published pre-releases. **0.2.0-alpha.1** Nessus Import is implemented on `feature/nessus-import` and is waiting for review. It is not merged or published. See [STATUS.md](STATUS.md).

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
