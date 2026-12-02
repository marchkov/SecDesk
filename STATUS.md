# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **0.1.0-alpha.3** on `feature/release-updater` (PR #4).
Latest focus: AlmaLinux UAT backup fix on HEAD `decb0c5a0e96b0f9c3a4ad2382ebd503aeb6e534` — ephemeral storage exclusion (sessions), private recovery `0700`/`0600`, incomplete point quarantine. **Feature scope frozen.** CI green: 113 tests, 595 assertions, 0 skipped (PHP 8.4/8.5).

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
- Health-check `assertReady()` executes `--ready` and verifies effective runtime UID; AlmaLinux uses narrowly scoped sudoers + `health_check_php`; setuid runners rejected.
- `StorageBackupPolicy`: exclude sessions/tmp/cache/updates/install from `storage.zip`; unreadable persistent fails closed; recovery artifacts deploy-private; `rp-*.failed` quarantine.

### Not done
- Merge / publish
- MariaDB updater verification on disposable host
- 0.2.0 Nessus Import

## Next
Owner AlmaLinux UAT: re-run offline apply with PHP session files present (see `docs/updater-uat.md`). Do not merge/publish. Do not start Nessus.
