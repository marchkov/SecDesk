# Current status
Date: 2026-12-03
Current phase: 0.1.0 Foundation — **0.1.0-alpha.3** on `feature/release-updater` (PR #4).
Latest focus: AlmaLinux rollback fix — restore FS metadata/ACLs, post-rollback runtime health check, sync web status mirror; CI group activation for fail-closed chgrp; silence `FilesystemMetadataTest` `mkdir(): File exists` warnings; restore Composer unlimited process-timeout after `sudo -u runner` dropped setup-php’s `COMPOSER_PROCESS_TIMEOUT=0`. **Feature scope frozen.**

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

### Not done
- Merge / publish
- MariaDB updater verification on disposable host
- 0.2.0 Nessus Import

## Next
Owner AlmaLinux UAT: re-run apply + `rollback --confirm`; confirm HTTP 200 and Admin phase `rolled_back`. Do not merge/publish. Do not start Nessus.
