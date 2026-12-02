# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation (`0.1.0-alpha.1`) on `feature/installer-auth-foundation` (PR https://github.com/marchkov/SecDesk/pull/2).
Latest focus: Foundation final review fixes — awaiting technical acceptance.

## Phase 0
Accepted and merged (PR #1).

## Implemented
- Foundation installer/auth/RBAC/migrations/i18n/themes.
- Final review fixes: strict disposable MariaDB test isolation, per-user locale UI, username binary parity, HTTPS setup secrets, session ownership, SQLite symlink rejection, full MariaDB HTTP wizard, process-level concurrent last-admin test.

## Not accepted yet
0.1.0 checkbox remains unchecked until technical acceptance + owner testing.

## Out of scope
Nessus import, vulnerability management, Wazuh, portable DB wizard.

## Verified locally (final review fixes)
- `composer validate --strict` — OK
- `composer test` — 49 tests, 244 assertions; 7 skipped (MariaDB not configured locally)
- `composer phpstan` — OK
- `composer cs` — OK
- `composer audit --locked` — no advisories

## Next
Technical acceptance of PR #2. Do not merge/release/start 0.2.0 until accepted.
