# Current status
Date: 2026-12-02
Current phase: Phase 0 — project foundation (implementation branch pending review).
Branch: `feature/project-foundation` (PR to `main`).

## Agreed
Product scope, technology stack, dual database portability, Nessus-first and Wazuh-ready design, review workflow.

## Implemented (this branch)
- Minimal MVC directory skeleton (`public/`, `app/*`, `config/`, `database/{sqlite,mariadb}/migrations`, `storage/`, `bin/`, `tests/`).
- Composer project with PHP ^8.4, PSR-4 autoload (`SecDesk\\` → `app/`).
- Dev tooling: PHPUnit 11, PHPStan level 8, PHPCS PSR-12.
- Secure config template (`config/config.example.php`); runtime `config/config.php` gitignored.
- `ConnectionFactory` for SQLite/MariaDB PDO bootstrap defaults (WAL/foreign_keys/busy_timeout; exception mode; no emulate prepares).
- GitHub Actions CI (PHP 8.4, PHPCS, PHPStan, PHPUnit with SQLite + MariaDB service, basic secret scan).
- Smoke tests (autoload, config shape, directory layout, SQLite PDO; MariaDB when DSN env is set).
- `.gitignore` / `.gitattributes` hardened for secrets, databases, storage contents, scanner artifacts and LF normalization.
- Development notes in `docs/development.md`.

## Not implemented (explicitly out of Phase 0 scope)
- Web installer, auth/RBAC, schema migrations content, business logic.
- Nessus CSV import, Wazuh adapter, UI themes/localization runtime.
- Portable backup/restore wizard.

## Phase 0 criteria
| Criterion | Status | Evidence |
| --- | --- | --- |
| Documentation and agent rules present | Done (prior) | Root docs + `.cursor/rules/secdesk.mdc` |
| Minimal project skeleton | Done | Directories listed above |
| Composer + PSR-4 | Done | `composer.json` / `composer.lock` |
| PHP 8.4 constraint | Done | `composer.json` / CI matrix |
| PSR-12 tooling | Done | `phpcs.xml`, CI step |
| PHPUnit + smoke test | Done | `tests/SmokeTest.php` |
| PHPStan | Done | `phpstan.neon`, CI step |
| GitHub Actions CI | Done | `.github/workflows/ci.yml` |
| SQLite + MariaDB test wiring | Partial locally / Done in CI design | Local MariaDB skipped (no DSN); CI service configured |
| Secure configuration baseline | Done | example config, gitignore, deny `.htaccess` |
| No secrets / real infra data in Git | Done locally | gitignore + secret scan step; PR review still required |
| Installer / auth / Nessus / Wazuh | Not in scope | Deferred to later milestones |

## Verified locally (this branch)
- `composer test` → OK (5 tests, 27 assertions, 1 skipped: MariaDB DSN unset)
- `composer phpstan` → OK (level 8, no errors)
- `composer cs` → OK (PSR-12)
- `composer validate --strict` → OK
- MariaDB smoke path not executed on the developer workstation (no local MariaDB). Expected to run in GitHub Actions.

## Blockers / open questions
- Actual Wazuh deployment/version, confirmed network CIDRs, exact deployment environment, retention policy.
- License still undecided (`composer.json` uses `proprietary` placeholder).
- Required PHP extension checklist for the future installer is not frozen beyond current Composer `require`/`suggest`.
- None of the above blocks Phase 0 skeleton review.

## Next
Owner/technical review of Phase 0 PR. Do not start 0.1.0 (installer/auth/migrations) until Phase 0 is accepted.
