# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **0.1.0-alpha.3** Release Management & Updater on `feature/release-updater` (PR pending).
Latest focus: signed online/offline updater (CLI + Admin UI); private-first.

## Phase 0
Accepted and merged (PR #1).

## 0.1.0-alpha.1 — historical evidence
- Technically accepted, merged, tagged `v0.1.0-alpha.1`.

## 0.1.0-alpha.2 — technical acceptance, release, and owner UAT
- PR #3 accepted; tag `v0.1.0-alpha.2`; package SHA-256 `66a3726fc622db7b6ce1140e15a6bc41fc003dc811c2ee78581c037102d3520f`.
- **Owner UAT accepted** on PHP 8.5 / Apache / aaPanel / SQLite (eight checks: login, session navigation, version, users, audit, client IP, locale/theme, logout/login).

## 0.1.0-alpha.3 (this branch — not merged)
Implemented (pending CI/PR review):
- Update stack: providers, PackageVerifier (SHA-256 + Ed25519), planner, backup, maintenance, config migrator, engine, rollback, health checks, repository
- CLI `bin/update.php`; Admin → Updates; migration `005_update_management`
- Signing via `bin/sign-release-bundle.php`; packaging workflow verifies signed bundles with ephemeral CI keys
- Docs: `docs/updater.md` + architecture/security/requirements/database/upgrade updates

### Verified
- Local (Windows, no sodium): non-crypto updater tests pass; signed tests skipped
- CI HEAD `c1c042f`: Quality https://github.com/marchkov/SecDesk/actions/runs/46935621434 (PHP 8.4 + 8.5)
- Package workflow: https://github.com/marchkov/SecDesk/actions/runs/46935621351

### Not done
- Merge / publish (await technical review)
- 0.2.0 Nessus Import

## Next
Technical review of https://github.com/marchkov/SecDesk/pull/4. Do not start Nessus Import.
