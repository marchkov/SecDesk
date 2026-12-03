# Current status
Date: 2026-12-03
Current phase: 0.1.0 Foundation — **0.1.0-alpha.3** on `feature/release-updater` (PR #4).
Latest focus: rollback now restores the previous installed inventory (including absence) and ignores stale `previous_files` entries that the recovery archive does not contain. Disposable UAT fixtures add a signed health-failure package and a deterministic crash interrupt. AlmaLinux 10 clean-install procedure is documented. **Feature scope frozen.**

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
- Rollback, automatic rollback, and crash recovery restore `installed-inventory.json` from the recovery snapshot, or remove it when the file was absent. Stale snapshot and legacy `previous_files` entries are trusted only when `application.zip` restored matching bytes. Inventory publish is atomic and fail-closed. A `committing` crash publishes `incoming_files` before `succeeded`.
- Disposable UAT: signed `0.1.0-alpha.4` success package, signed `0.1.0-alpha.5` post-mutation health-failure package, and `bin/uat-interrupt-apply.php` (waits for a real mutation phase and recovery point; not in the release ZIP).
- Clean AlmaLinux 10 deployment procedure: `docs/deployment-almalinux.md` (Caddy, PHP-FPM 8.5, SQLite, SELinux enforcing, separate deploy/runtime users, release ZIP only).

### Verified
- Linux CI on `6439eb695e474f97b53e8723ccee279130564d5c`, push and pull_request: Quality PHP 8.4 and PHP 8.5 each **OK (124 tests, 757 assertions)** with SQLite and MariaDB; PHPStan clean; Release package job succeeded.
  - Push CI: https://github.com/marchkov/SecDesk/actions/runs/47061688980
  - Pull request CI: https://github.com/marchkov/SecDesk/actions/runs/47061699682
  - Push release package: https://github.com/marchkov/SecDesk/actions/runs/47061688881
  - Pull request release package: https://github.com/marchkov/SecDesk/actions/runs/47061699623
- Portable ZIP from pull_request run 47061699623: `SecDesk-0.1.0-alpha.3.zip` SHA-256 `563876b882bfd43843b024bbb5569458046860fc757b184d4ac620032a79049b` (matches the artifact `.sha256`).
- This workstation is Windows. Privileged updater tests require directory mode 0750, which this PHP cannot create, so those assertions were not executed locally. The counts above are the Linux CI runs.

### Not done
- Merge / publish
- Owner AlmaLinux UAT of the inventory restore (re-provision, then the documented Apply → Rollback, health-failure, and crash procedures)
- MariaDB updater verification on disposable host
- 0.2.0 Nessus Import

## Next
Owner AlmaLinux UAT on a disposable tree: re-run `php bin/update.php provision` so privileged tools match this HEAD, then repeat two Apply → Rollback cycles of the same signed package and the documented health-failure and crash-recovery procedures in `docs/updater-uat.md`. Confirm `installed-inventory.json` returns to absence (fresh alpha.3) and both markers are removed each time. Do not merge/publish. Do not start Nessus. After owner UAT, the next milestone is Nessus Import.
