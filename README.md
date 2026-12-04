# SecDesk

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

**From vulnerability detection to verified remediation.**

SecDesk does not replace existing security tools. It connects their findings to the administrator's daily work.

The purpose of SecDesk is to collect, correlate, prioritize and transform vulnerability information into actionable remediation tasks, and subsequently verify that the identified problems have been resolved.

Nessus, Wazuh and CESNET CyberFeed complement each other:

- **Nessus** — network vulnerability discovery.
- **Wazuh** — endpoint information, software inventory and vulnerability detection.
- **CESNET CyberFeed** — external security advisories and emerging threats.
- **SecDesk** — consolidated operational overview, prioritization, remediation tracking and verification.

PHP 8.4+ (tested on 8.4 and 8.5), PDO, SQLite by default and MariaDB as an equal alternative. Czech and English, dark and light, local assets only. No real infrastructure data in Git.

## Implemented and planned

Implemented in 0.1 and 0.2: installation, local authentication and RBAC, SQLite and MariaDB, release packaging and the updater, Nessus CSV import, asset inventory, networks, findings, observations, identity enrichment, Dashboard, search and pagination.

Planned, and not in this version: Wazuh and asset groups, rules and remediation, verification of later scans, scheduled API synchronization, CESNET CyberFeed, reporting, and LDAP. Those milestones are planning targets, not delivery commitments. See [ROADMAP.md](ROADMAP.md).

## Product principles

- Consistency.
- Simplicity.
- Intuitive operation.
- Automate reliably determinable decisions.
- Request human intervention only when genuinely necessary.
- Reduce administrative workload rather than introduce another system requiring continuous manual maintenance.

The application stays a lightweight plain-PHP workspace. It does not add a framework, a queue, or a mandatory external service for the screens that already exist.

## License

SecDesk is released under the [MIT License](LICENSE). Copyright (c) 2026 Denis Marchkov.

Third-party notices for bundled assets and development tools are in [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).

Read [CONTEXT.md](CONTEXT.md), [AGENTS.md](AGENTS.md), [ROADMAP.md](ROADMAP.md), [STATUS.md](STATUS.md), [ARCHITECTURE.md](ARCHITECTURE.md), [REQUIREMENTS.md](REQUIREMENTS.md), [DATABASE.md](DATABASE.md), [SECURITY.md](SECURITY.md), [CHANGELOG.md](CHANGELOG.md), [installation](docs/installation.md), [authentication](docs/authentication.md), [deployment](docs/deployment.md), [development](docs/development.md), [Nessus](docs/integrations/nessus.md), [Wazuh](docs/integrations/wazuh.md).

## Current state

Phase 0 accepted. **0.1.0-alpha.2** and **0.1.0-alpha.3** are published pre-releases. **0.2.0-alpha.1** has passed practical acceptance on `feature/nessus-import`, PR #5. It is not merged or published. See [STATUS.md](STATUS.md).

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
