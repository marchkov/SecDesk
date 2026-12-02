# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **v0.1.0-alpha.1** technical release on `main`.
Latest focus: Distribution packaging fix (portable ZIP forward-slash paths) and rebuilt alpha.1 assets.

## Phase 0
Accepted and merged (PR #1).

## 0.1.0-alpha.1 — technical acceptance
- PR #2 technically accepted at HEAD `84672a6` and merged to `main` as `5225868`.
- CI independently verified on PHP 8.4 and PHP 8.5: **58 tests, 384 assertions**, no skips (per PHP version).
- Tag: `v0.1.0-alpha.1` (pre-release) at `770e8d3`; distribution assets rebuilt after ZIP path-separator fix.
- Rebuilt package SHA-256: `d7353e20e7b882f884eb7699ca9211e1c6b3b6e0ee697a8e282dcb256ab43a96` (Linux CI unzip verified: https://github.com/marchkov/SecDesk/actions/runs/46922977346).
- **Production acceptance / manual UAT:** pending on target host (PHP 8.5, Apache/PHP-FPM/aaPanel, SQLite, HTTPS, DocumentRoot `public/`).

## Implemented (alpha.1)
- Foundation installer/auth/RBAC/migrations/i18n/themes (dark default).
- Security: PDO `array_replace`, remote MariaDB TLS verify, installer HTTPS before credential UI.
- PHP 8.4 minimum; CI matrix PHP 8.4 + 8.5 (`Pdo\Mysql::ATTR_*` for TLS options).
- Portable release packaging: `bin/build-release-package.php`, Linux `unzip` verification workflow.

## Out of scope / not started
- 0.1.0-alpha.2 Release Management & Updater (roadmap only; not implemented).
- 0.2.0 Nessus Import and later milestones.

## Next
Redeploy using rebuilt `SecDesk-0.1.0-alpha.1.zip`, then owner UAT on `https://secdesk.marchkov.cz/`. Do not start updater or 0.2.0 yet.
