# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation (`0.1.0-alpha.1`) — implementation on `feature/installer-auth-foundation` pending technical review and owner testing.
Branch/PR: to be linked after push.

## Phase 0
Accepted. Merge commit on `main` includes PR #1 (`82a2864` + acceptance). CI evidence: https://github.com/marchkov/SecDesk/actions/runs/46898851353

## Implemented (0.1.0-alpha.1 branch)
- Paired SQLite/MariaDB migrations + MigrationManager + dialect adapters + ConnectionFactory TLS/DSN validation.
- Multi-step installer with setup token, concurrency lock, non-empty DB refusal, atomic config write, post-install lock.
- Local auth (Argon2id/default), sessions, CSRF, rate limiting, idle/absolute timeouts, session revocation.
- RBAC Admin/Technician/Viewer with server-side Gate; Administration Users/Settings/Database/Audit; profile password change.
- Bootstrap 5 local assets, cs/en i18n, light/dark themes, empty Dashboard with explicit no-scan disclaimer.
- Automated Foundation tests (SQLite local; MariaDB required in CI).

## Not accepted yet
0.1.0 checkbox remains unchecked until technical review + owner testing.

## Out of scope (not started)
Nessus import, vulnerability management, Wazuh, portable DB wizard.

## Verified locally
- `composer validate --strict` OK
- `composer test` OK (18 tests, 99 assertions, 2 skipped: MariaDB unset)
- `composer phpstan` OK (level 8)
- `composer cs` OK
- `composer audit --locked` OK (no advisories)

## Next
Technical review of Foundation PR. Manual UAT of installer/login/themes. Do not start 0.2.0.
