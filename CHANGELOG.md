# Changelog
## Unreleased

### Added
- Phase 0 project foundation: directory skeleton, Composer PSR-4 autoloading, PHP 8.4 constraint.
- Development tooling: PHPUnit, PHPStan (level 8), PHPCS (PSR-12).
- GitHub Actions CI for coding standards, static analysis, and SQLite/MariaDB smoke tests.
- `config/config.example.php` and `SecDesk\Database\ConnectionFactory` for dual-engine PDO bootstrap.
- `docs/development.md` with local setup, web-server guidance and quality commands.

### Changed
- Database parity tests now exercise SQLite and MariaDB exclusively through `ConnectionFactory::createFromConfig()`.
- PDO engine extensions are conditional (`suggest` + runtime validation) instead of hard-requiring `ext-pdo_sqlite`.
- Storage Git rules use deny-by-default allowlisting; Apache `.htaccess` uses 2.4 `Require` syntax only.
- SQLite connections set `PRAGMA synchronous = FULL` in addition to WAL/foreign_keys/busy_timeout.

### Notes
- No application features (installer, auth, imports, integrations) are released yet.
- CI basic secret scan is a shallow heuristic; see `docs/development.md`.
