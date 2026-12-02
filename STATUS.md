# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **0.1.0-alpha.3** on `feature/release-updater` (PR #4).
Latest focus: third-review (6156909693) containment — runtime-writable ancestors, fail-closed writers.lock, WriterGate 0640 / no group-write tools+state, UpdateIdentityLinuxTest exit codes + HTTP probes.

## 0.1.0-alpha.2
Owner UAT accepted (PHP 8.5 / Apache / aaPanel / SQLite).

## 0.1.0-alpha.3 (not merged)
### Implemented (third review pass)
- Ancestors effectively writable by `update.runtime_user` refused (owner+u+w, group+g+w, non-sticky o+w; sticky `/tmp` exception). aaPanel `/www/wwwroot` www-owned parents documented; no automatic chmod of shared panel dirs.
- Provisioned trees fail closed if `writers.lock` missing, symlink, or inaccessible (`public/index.php` + `Application`).
- Privileged state/tools: mode 0640/0750, reject group-write; `.provisioned` marker.
- `UpdateIdentityLinuxTest`: `runAs` returns int exit codes; runtime HTTP via `Application::handle`.
- Test harness: nested app/vendor trees world-readable for nobody health; identity marker asserted as deploy.
- Rollback: do not unlink base files restored from application.zip when previous inventory is empty.
- PathGuard atomic writes preserve uid/gid so 0640 runtime group-read survives maintenance/journal updates.
- Dual-identity CI users unchanged; fresh Quality + Package CI required on final HEAD.

### Not done
- Merge / publish
- 0.2.0 Nessus Import

## Next
Owner re-review of PR #4 after green CI on third-review HEAD. Do not merge/publish. Do not start Nessus.
