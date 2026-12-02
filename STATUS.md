# Current status
Date: 2026-12-02
Current phase: Phase 0 — project foundation (review fixes on PR #1; pending acceptance).
Branch: `feature/project-foundation` (PR https://github.com/marchkov/SecDesk/pull/1).

## Agreed
Product scope, technology stack, dual database portability, Nessus-first and Wazuh-ready design, review workflow.
Architecture and project structure from commit `e8cb898` accepted; CI run `46897970143` was green. Review fixes required before Phase 0 acceptance.

## Implemented (this branch)
- Minimal MVC directory skeleton, Composer PSR-4, PHP ^8.4, PHPUnit/PHPStan/PHPCS, GitHub Actions CI.
- `ConnectionFactory` dual-engine bootstrap with runtime PDO driver checks; SQLite pragmas include `synchronous=FULL`.
- Database parity smoke tests for SQLite and MariaDB through `createFromConfig()` (CRUD, transactions, FK, UTF-8 Czech, invalid config).
- Composer no longer hard-requires `ext-pdo_sqlite`; engine drivers are conditional/`suggest`.
- Storage Git deny-by-default allowlist; Apache 2.4-only `.htaccess` denies; web-server DocumentRoot docs.
- Documented CI secret-scan limitations.

## Not implemented (explicitly out of Phase 0 scope)
- Web installer, auth/RBAC, schema migrations content, business logic.
- Nessus CSV import, Wazuh adapter, UI themes/localization runtime.
- Portable backup/restore wizard.

## Phase 0 criteria
| Criterion | Status | Evidence |
| --- | --- | --- |
| Documentation and agent rules present | Done | Root docs + `.cursor/rules/secdesk.mdc` |
| Minimal project skeleton | Done | Directory layout |
| Composer + PSR-4 | Done | `composer.json` / `composer.lock` |
| PHP 8.4 constraint | Done | `composer.json` / CI |
| PSR-12 / PHPStan / PHPUnit | Done | Tooling + CI |
| SQLite + MariaDB via ConnectionFactory | Done (verify in CI) | `tests/DatabaseConnectionTest.php` |
| Secure config / storage / Apache baseline | Done | example config, gitignore, Apache 2.4 htaccess |
| No secrets / real infra data in Git | Done locally | gitignore + heuristic scan; review still required |
| Phase 0 acceptance checkbox | Unchecked | Awaiting technical acceptance after review fixes |
| Installer / auth / Nessus / Wazuh | Not in scope | Deferred |

## Verified locally (review-fix commit)
- `composer validate --strict` → OK
- `composer test` → OK (11 tests, 53 assertions, 1 skipped: MariaDB unset locally)
- `composer phpstan` → OK
- `composer cs` → OK
- MariaDB parity is required in CI (`SECDESK_REQUIRE_MARIADB=1` + structured host/db/user env).

## Blockers / open questions
- Actual Wazuh deployment/version, confirmed network CIDRs, exact deployment environment, retention policy.
- License still undecided (`proprietary` placeholder).
- None blocks Phase 0 acceptance once CI is green on the review-fix commit.

## Next
Technical acceptance of PR #1 after CI verification. Do not start 0.1.0 until Phase 0 is accepted. Do not merge without owner approval.
