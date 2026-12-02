# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **0.1.0-alpha.3** Release Management & Updater on `feature/release-updater` (PR #4).
Latest focus: PR #4 blocking review fixes (privilege separation, recovery journal, DB backup/restore, regression tests).

## Phase 0
Accepted and merged (PR #1).

## 0.1.0-alpha.1 — historical evidence
- Technically accepted, merged, tagged `v0.1.0-alpha.1`.

## 0.1.0-alpha.2 — technical acceptance, release, and owner UAT
- PR #3 accepted; tag `v0.1.0-alpha.2`; package SHA-256 `66a3726fc622db7b6ce1140e15a6bc41fc003dc811c2ee78581c037102d3520f`.
- **Owner UAT accepted** on PHP 8.5 / Apache / aaPanel / SQLite (eight checks: login, session navigation, version, users, audit, client IP, locale/theme, logout/login).

## 0.1.0-alpha.3 (this branch — not merged)
### Implemented
- Update stack with privilege separation: web inbox vs deploy-owned `var/secdesk-update`
- Recovery journal, single lock across apply/rollback, standalone `bin/update-recover.php`
- SQLite `VACUUM INTO`; MariaDB `mariadb-dump` / client restore
- Exact signed inventory; trusted exclusive staging; subprocess health checks; writer drain
- Admin → Updates prepare-only; CLI apply; docs bootstrap alpha.2→3

### Verified
- Prior CI on `bd37962`: 93 tests / 459 assertions (PHP 8.4 + 8.5) — before trust-boundary rewrite
- Local Windows: no ext-sodium; signed updater tests skipped until CI
- Re-run CI required after blocking-review commits

### Not done
- Merge / publish (await re-review after blocking fixes)
- 0.2.0 Nessus Import

## Next
Push blocking-review fixes on PR #4; wait for CI + owner technical re-review. Do not merge/publish. Do not start Nessus Import.
