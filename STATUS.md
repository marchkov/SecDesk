# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation (`0.1.0-alpha.1`) on `feature/installer-auth-foundation` (PR https://github.com/marchkov/SecDesk/pull/2).
Latest focus: Final targeted security fixes (PDO option merge + MariaDB TLS verify; installer HTTPS before credential UI).

## Phase 0
Accepted and merged (PR #1).

## Implemented
- Foundation installer/auth/RBAC/migrations/i18n/themes.
- Final review fixes: strict disposable MariaDB test isolation, per-user locale UI, username binary parity, HTTPS setup secrets, session ownership, SQLite symlink rejection, full MariaDB HTTP wizard, process-level concurrent last-admin test.
- Targeted security fixes: `array_replace` for PDO options (preserve `ATTR_*` keys); remote MariaDB always verifies server cert + checks negotiated `Ssl_cipher`; installer blocks credential forms (including setup token) without HTTPS unless `SECDESK_ALLOW_INSECURE_INSTALL` / `allow_insecure_install`; written config never disables `cookie_secure`/`require_https` from empty/HTTP app URL alone.

## Not accepted yet
0.1.0 checkbox remains unchecked until technical acceptance + owner testing.

## Out of scope
Nessus import, vulnerability management, Wazuh, portable DB wizard.

## Verified locally (targeted security fixes)
- `composer validate --strict` — OK
- `composer test` — 58 tests, 274 assertions; 7 skipped (MariaDB not configured locally)
- `composer phpstan` — OK
- `composer cs` — OK
- `composer audit --locked` — no advisories

## CI (PR #2 / HEAD `4da6b2e`)
- Push run: https://github.com/marchkov/SecDesk/actions/runs/46917650451 — success
- PR run: https://github.com/marchkov/SecDesk/actions/runs/46917666055 — success

## Next
Technical acceptance of PR #2. Do not merge/release/start 0.2.0 until accepted.
