# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation (`0.1.0-alpha.1`) on `feature/installer-auth-foundation` (PR https://github.com/marchkov/SecDesk/pull/2).
Latest focus: Foundation technical review fixes (P1/P2) — awaiting re-review.

## Phase 0
Accepted and merged (PR #1). CI evidence: https://github.com/marchkov/SecDesk/actions/runs/46898851353

## Implemented
- Foundation installer/auth/RBAC/migrations/i18n/themes.
- Default Dark theme with cookie + per-user preferences + admin defaults.
- Review fixes: installer probe/locks/session state/password hashing/path validation; atomic last-admin; HTTPS fail-closed + trusted proxies; body-only secrets/CSRF; hashed session IDs; migration checksum verification; expanded HTTP integration tests.

## Not accepted yet
0.1.0 checkbox remains unchecked until technical re-review + owner testing.

## Out of scope
Nessus import, vulnerability management, Wazuh, portable DB wizard.

## Verified locally (review fixes)
- `composer validate --strict` — OK
- `composer test` — 39 tests, 209 assertions; 6 skipped (MariaDB not configured locally; CI must not skip)
- `composer phpstan` — OK
- `composer cs` — OK
- `composer audit --locked` — no advisories

## Manual acceptance checklist (owner)
- [ ] Fresh SQLite install via `/install` (token → finish → login)
- [ ] Fresh MariaDB install with empty DB; remote TLS fields validated
- [ ] Theme switcher dark/light on installer, login, app; no flash; Light preference preserved
- [ ] Two users keep independent theme preferences; Viewer cannot change admin defaults
- [ ] Last admin cannot demote/deactivate self when alone
- [ ] HTTPS production refuses insecure session cookies; proxy only with `trusted_proxies`
- [ ] CSRF rejection on login/mutations; RBAC denies Viewer admin routes

## Next
Technical re-review of PR #2. Do not merge/release/start 0.2.0.
