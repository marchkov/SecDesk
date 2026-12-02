# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **0.1.0-alpha.3** on `feature/release-updater` (PR #4).
Latest focus: final updater stabilization (review 6158870726) on HEAD `f0239ab8c2f0377c9606457bb0160e180cb0a0a3` — backup coverage, `resources/` inventory, containment-before-mutate, supplementary groups/ACL, front-controller maintenance test, MariaDB updater gated, disposable SQLite UAT fixtures. **Feature scope frozen.** CI green: PHP 8.4/8.5 Quality `OK (103 tests, 521 assertions)`, 0 skipped; Package green.

## 0.1.0-alpha.2
Owner UAT accepted (PHP 8.5 / Apache / aaPanel / SQLite).

## 0.1.0-alpha.3 (not merged)
### Implemented
- Dual-identity deploy:runtime FS model (no world a+/0777; config 0640 group-read).
- Ancestors effectively writable by runtime refused (owner/group/supplementary groups/ACL write; sticky `/tmp` exception).
- Containment validated before privileged apply mutations; provision required before apply.
- Recovery backup includes every updater-managed path (incl. `resources/`, docs, top-level docs, `config.example.php`).
- `resources/` in managed release inventory + portable package builder.
- Front-controller (`public/index.php`) maintenance behavior covered by PHPUnit.
- MariaDB apply/rollback disabled until verified (`SECDESK_ALLOW_MARIADB_UPDATE=1` override).
- Disposable SQLite UAT: `bin/uat-prepare-disposable-update.php` + `docs/updater-uat.md`.

### Not done
- Merge / publish
- MariaDB updater verification on disposable host
- 0.2.0 Nessus Import

## Next
Owner practical UAT on disposable SQLite (see `docs/updater-uat.md`). Do not merge/publish. Do not start Nessus.
