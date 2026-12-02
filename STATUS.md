# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **v0.1.0-alpha.1** technical release on `main`.
Latest focus: Initial alpha release packaging and deployment guidance for `https://secdesk.marchkov.cz/`.

## Phase 0
Accepted and merged (PR #1).

## 0.1.0-alpha.1 — technical acceptance
- PR #2 technically accepted at HEAD `84672a6` and merged to `main` as `5225868`.
- CI independently verified on PHP 8.4 and PHP 8.5: **58 tests, 384 assertions**, no skips (per PHP version).
- Tag: `v0.1.0-alpha.1` (pre-release).
- **Production acceptance / manual UAT:** pending on target host (PHP 8.5, Apache/PHP-FPM/aaPanel, SQLite, HTTPS, DocumentRoot `public/`).

## Implemented (alpha.1)
- Foundation installer/auth/RBAC/migrations/i18n/themes (dark default).
- Security: PDO `array_replace`, remote MariaDB TLS verify, installer HTTPS before credential UI.
- PHP 8.4 minimum; CI matrix PHP 8.4 + 8.5 (`Pdo\Mysql::ATTR_*` for TLS options).

## Out of scope / not started
- 0.1.0-alpha.2 Release Management & Updater (roadmap only; not implemented).
- 0.2.0 Nessus Import and later milestones.

## Next
Owner UAT on `https://secdesk.marchkov.cz/` using the published distribution package. Then schedule 0.1.0-alpha.2 (updater) — do not start 0.2.0 yet.
