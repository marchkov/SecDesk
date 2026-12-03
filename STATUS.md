# Current status
Date: 2026-12-03
Current phase: 0.1.0 Foundation — **0.1.0-alpha.3** on `feature/release-updater` (PR #4).
Latest focus: AlmaLinux UAT follow-up — remove introduced hidden release markers on rollback (keep protected `resources/update/` tools); document auto-rollback + crash-recovery UAT. **Feature scope frozen.**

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
- Rollback restores `fs_metadata` (mode/owner/ACL); health-check as runtime before success; journal+web mirror stay in sync; failure → `manual_recovery`.
- Introduced-file cleanup removes hidden release markers (e.g. `resources/update/.uat-release-marker`); never unlinks protected update tools.

### Not done
- Merge / publish
- MariaDB updater verification on disposable host
- 0.2.0 Nessus Import

## Next
Owner AlmaLinux UAT: confirm introduced-marker cleanup; run documented auto-rollback + crash-recovery procedures in `docs/updater-uat.md`. Do not merge/publish. Do not start Nessus.
