# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation (`0.1.0-alpha.1`) on `feature/installer-auth-foundation` (PR https://github.com/marchkov/SecDesk/pull/2).
Latest focus: PHP 8.5 compatibility (CI matrix 8.4+8.5; keep minimum 8.4).

## Phase 0
Accepted and merged (PR #1).

## Implemented
- Foundation installer/auth/RBAC/migrations/i18n/themes.
- Final review + targeted security fixes (PDO `array_replace`, remote MariaDB TLS verify, installer HTTPS before credential UI).
- PHP 8.5 compatibility: CI matrix PHP 8.4 and 8.5; MariaDB TLS options via `Pdo\Mysql::ATTR_*`; docs updated for PHP 8.5 / Apache-FPM / aaPanel / SQLite / HTTPS target (`https://secdesk.marchkov.cz/`, DocumentRoot `public/`).

## Not accepted yet
0.1.0 checkbox remains unchecked until technical acceptance + owner testing.

## Out of scope
Nessus import, vulnerability management, Wazuh, portable DB wizard.

## Verified locally (PHP 8.5 compatibility changes)
- `composer validate --strict` — OK
- `composer test` — 58 tests, 274 assertions; 7 skipped (MariaDB not configured locally); PHP 8.4.28
- `composer phpstan` — OK
- `composer cs` — OK
- `composer audit --locked` — no advisories
- Dependency check: `composer why-not php 8.5` — no blocking packages (`php: ^8.4` already allows 8.5)

## CI (PR #2 / HEAD `f521c08`)
- Push run: https://github.com/marchkov/SecDesk/actions/runs/46919413470 — success
  - Quality (PHP 8.4): OK (58 tests, 384 assertions) — PHP 8.4.28
  - Quality (PHP 8.5): OK (58 tests, 384 assertions) — PHP 8.5.13
- PR run: https://github.com/marchkov/SecDesk/actions/runs/46919430100 — success (PHP 8.4 + 8.5)

## Next
Technical acceptance of PR #2. Do not merge/release/start 0.2.0 until accepted.
