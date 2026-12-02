# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **0.1.0-alpha.3** on `feature/release-updater` (PR #4).
Latest focus: second-review trust-boundary hardening (WriterGate identities, recovery engine, dual-identity CI). HEAD `ce6b7ad`.

## 0.1.0-alpha.2
Owner UAT accepted (PHP 8.5 / Apache / aaPanel / SQLite).

## 0.1.0-alpha.3 (not merged)
### Implemented (second review pass)
- Pre-provisioned `writers.lock` (0660); runtime opens read-only shared; gate all requests before bootstrap
- Authoritative maintenance only under `privileged_root` (no web-mirror gate)
- Single recovery engine (`resources/update/recovery-engine.php` → privileged `tools/`); MariaDB + SQLite; drain on rollback/recover
- Health check from privileged tools under `runtime_user`
- Confirm refusal side-effect free; journal crash windows (`failed_before_backup`, `committing`)
- Linux dual-identity PHPUnit + CI user provisioning

### Not done
- Merge / publish
- 0.2.0 Nessus Import

## Next
CI green on second-review commit; owner re-review. Do not merge/publish. Do not start Nessus.
