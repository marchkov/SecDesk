# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **0.1.0-alpha.3** on `feature/release-updater` (PR #4).
Latest focus: AlmaLinux UAT fix — health-check runner (no passwordless unrestricted sudo); prerequisites before mutate; UAT identities explicit; identity-test prerequisites documented. **Feature scope frozen.**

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
- `update.health_check_runner` (setuid helper) for deploy≠runtime health checks; optional scoped `health_check_allow_sudo`; assertReady before prepare/apply/rollback mutations.

### Not done
- Merge / publish
- MariaDB updater verification on disposable host
- 0.2.0 Nessus Import

## Next
Owner AlmaLinux UAT: install health-check runner, re-run PHPUnit (`--exclude-group identity`) and disposable offline apply (see `docs/updater-uat.md`). Do not merge/publish. Do not start Nessus.
