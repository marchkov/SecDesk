# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation (`0.1.0-alpha.1`) on `feature/installer-auth-foundation` (PR https://github.com/marchkov/SecDesk/pull/2).
Latest focus: default Dark theme via Bootstrap 5.3 color modes.

## Phase 0
Accepted and merged (PR #1). CI evidence: https://github.com/marchkov/SecDesk/actions/runs/46898851353

## Implemented
- Foundation installer/auth/RBAC/migrations/i18n as previously delivered.
- Default theme Dark for new installs and visitors without preference.
- Theme switcher on installer/login/app; cookie + DB persistence; anti-flash boot script.
- Migration `002_default_dark_theme` insert-if-missing on SQLite and MariaDB.

## Not accepted yet
0.1.0 checkbox remains unchecked until technical review + owner testing.

## Out of scope
Nessus import, vulnerability management, Wazuh, portable DB wizard.

## Verified locally (default dark theme)
- `composer validate --strict` — OK
- `composer test` — 23 tests, 112 assertions; 3 skipped (MariaDB not configured locally)
- `composer phpstan` — OK (0 errors)
- `composer cs` — OK (50 files)
- `composer audit --locked` — no advisories

## CI
- Commit `59e9390` — https://github.com/marchkov/SecDesk/actions/runs/46905588589 (push, success)
- PR #2 check — https://github.com/marchkov/SecDesk/actions/runs/46905601125 (pull_request, success)

## Next
Technical review of PR #2. Do not start 0.2.0.
