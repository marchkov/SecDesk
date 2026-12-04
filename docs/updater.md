# Updater architecture (0.1.0-alpha.3)

SecDesk updates are private-first: normal operation does not require Internet. Online private GitHub Releases and offline imported bundles share the same verification and installation pipeline.

## Privilege separation

| Area | Path | Who writes |
| --- | --- | --- |
| Untrusted inbox | `storage/updates/inbox/` | PHP-FPM / Admin (imports + prepared packages) |
| Web status mirror | `storage/updates/status.json` | Non-authoritative UI hint only |
| Privileged workspace | `var/secdesk-update/` (`update.privileged_root`) | Deploy identity only |

Provision once as deploy:

```bash
php bin/update.php provision
# writers.lock mode 0640 (group-read only); deploy owns the tree; set update.runtime_user
# privileged_root gets setgid (2750) so state renames keep the runtime group
```

Privileged workspace holds: `update.lock`, `writers.lock` (pre-provisioned stable inode), `journal.json`, **authoritative** `maintenance.json` (0640, group-readable, not group-writable), `.provisioned`, `recovery/`, `staging/`, `extract/`, `tools/recovery-engine.php`, `tools/health-check.php`, `installed-inventory.json`.

`php bin/update.php provision` (and the start of `apply`) copies `resources/update/recovery-engine.php` and `health-check.php` into `tools/` before mutation. Re-run `provision` after updating those sources so a later rollback uses the new engine. `apply` copies them again after a successful install so the privileged tools match the release that just landed.

- PHP-FPM opens `writers.lock` **read-only** for `LOCK_SH` on every request (including GET) before bootstrap.
- Once provisioned, a missing/inaccessible/symlink `writers.lock` **fails closed** (maintenance).
- Prefer dedicated **deploy** and **runtime** users. Never run privileged PHP from `storage/`.
- Authoritative maintenance is only under `privileged_root` (custom roots honored via `config.php`; web mirrors are not gates).
- Single recovery engine: `resources/update/recovery-engine.php` installed into privileged `tools/`; `bin/update-recover.php` is a thin wrapper only.
- Scope note: offline CLI apply/recovery is the supported secure core; online GitHub remains optional.

### Filesystem ownership model

| Path | Owner:group | Mode | Runtime |
| --- | --- | --- | --- |
| App root / ancestors | deploy (or root) | `0750` | traverse via group only; **not** writable |
| `app/`, `bin/`, `vendor/`, `public/`, `database/`, `resources/` | deploy:runtime | dirs `0750`, files `0640` | read/execute only |
| `config/config.php` | deploy:runtime | `0640` | group-read; **never** world-readable |
| `storage/` | deploy:runtime | dirs `2770` (setgid), files `0660` | group read/write (uploads, logs, SQLite WAL) |
| `privileged_root/` | deploy:runtime | `2750` (setgid) | traverse; no write |
| `privileged_root/recovery/` | deploy only | dirs `0700`, files `0600` | **not** runtime-readable (dumps/zips/config) |
| `writers.lock`, `maintenance.json`, journal | deploy:runtime | `0640` | group-read only |
| `tools/*.php` | deploy:runtime | `0750` | group execute; no write |

Deploy must be a member of the runtime group so `chgrp` after atomic renames succeeds. World/`0777` shortcuts are not used.

Directories that an upgrade creates, such as `app/Views/networks`, are `chmod`/`chgrp` after `mkdir`. `mkdir` alone keeps the process umask, so umask `0077` would leave them mode `0700` and PHP-FPM could not read the new screens. An existing directory that is not group-traversable is repaired the same way. When SELinux is enforcing, the new path copies its parent label with `chcon --reference`. That does not disable SELinux and does not relabel the rest of the tree. A clean install still needs the `restorecon` step in `docs/deployment-almalinux.md`.

Containment also treats **supplementary groups** and POSIX **ACL write grants** (`getfacl`) as runtime-writable when present.

`resources/` is part of the managed release inventory and recovery backup. MariaDB apply/rollback stays disabled until verified (`SECDESK_ALLOW_MARIADB_UPDATE=1` override). See `docs/updater-uat.md` for disposable SQLite UAT commands.

### Runtime health check (no unrestricted sudo / no generic setuid)

Post-apply health checks must run as `update.runtime_user` (PHP-FPM). SecDesk never silently substitutes the deploy user. `assertReady()` **executes** `health-check.php --ready` and verifies the probe’s effective UID before maintenance, backup, or mutation.

| Mode | Config | When |
| --- | --- | --- |
| Same identity | (none) | Process euid already is `runtime_user` |
| Scoped sudo (AlmaLinux) | `health_check_allow_sudo=true` + absolute `health_check_php` | Deploy has **no** general sudo; only a Cmnd_Alias for health-check.php |
| Non-setuid helper | `health_check_runner` absolute path | Helper must **not** be setuid/setgid; root or deploy-owned; ancestors not runtime-writable |

Unprivileged `setpriv` cannot switch UID. Generic setuid helpers are rejected.

#### AlmaLinux health check (concrete)

App at `/opt/secdesk`, deploy `secdesk-deploy`, runtime `secdesk-www`, PHP `/usr/bin/php`:

```bash
# 1) As root — install narrowly scoped sudoers (edit paths first):
cp resources/update/secdesk-health-sudoers.almalinux.example /etc/sudoers.d/secdesk-health
# Edit Cmnd_Alias paths, then:
chmod 440 /etc/sudoers.d/secdesk-health
visudo -cf /etc/sudoers.d/secdesk-health

# 2) config/config.php (fragment):
# 'runtime_user' => 'secdesk-www',
# 'deploy_user' => 'secdesk-deploy',
# 'health_check_allow_sudo' => true,
# 'health_check_php' => '/usr/bin/php',
# 'health_check_runner' => null,

# 3) Verify as secdesk-deploy (must succeed without a password prompt):
sudo -n -u secdesk-www -- /usr/bin/php \
  /opt/secdesk/var/secdesk-update/tools/health-check.php \
  --ready /opt/secdesk secdesk-www
```

Sudoers content (from the example file):

```text
Defaults:secdesk-deploy !requiretty
Cmnd_Alias SECDESK_HEALTH_READY = /usr/bin/php /opt/secdesk/var/secdesk-update/tools/health-check.php --ready /opt/secdesk secdesk-www
Cmnd_Alias SECDESK_HEALTH_VERIFY = /usr/bin/php /opt/secdesk/var/secdesk-update/tools/health-check.php /opt/secdesk [0-9A-Za-z.+_-]* [0-9]* secdesk-www
secdesk-deploy ALL=(secdesk-www) NOPASSWD: SECDESK_HEALTH_READY, SECDESK_HEALTH_VERIFY
```

Readiness is an exact command. Verification allows one version token and one numeric schema between the application root and the runtime user. Do not end the script path with `*`: that wildcard accepts arbitrary extra arguments. On AlmaLinux set `update.privileged_root` to the absolute path `/opt/secdesk/var/secdesk-update` (no `..` segment). Sudo globs still treat `*` as any characters, including spaces, so confirm `sudo -l -U secdesk-deploy` shows only these two aliases.

### Deployment containment (aaPanel / shared parents)

`php bin/update.php provision` / apply **refuse** trees whose ancestors are effectively writable by `update.runtime_user` (owner+u+w, group+g+w, or non-sticky world-write). Example that is **unsafe** for privileged updates:

- `/www/wwwroot` → `www:www` `0755` (runtime owns the parent)
- app → `root:www` `0750`

Even with a hardened app directory, the runtime can **rename/replace** it because it can write the parent. SecDesk will **not** automatically change shared aaPanel directory permissions.

Safe alternatives (pick one; document in the host runbook):

1. Place SecDesk outside the www-owned tree, e.g. `/opt/secdesk` owned by deploy/root (`0750`), DocumentRoot / alias → `/opt/secdesk/public`.
2. Ensure every ancestor of the app root and `privileged_root` is owned by deploy or root **without** group/world write for the PHP-FPM user (do this only on directories you control—not by weakening other vhosts).
3. Keep a www-owned tree for static hosts, but run SecDesk from a deploy-owned path as in (1).

## Components

| Component | Role |
| --- | --- |
| `ReleaseProvider` | Lists/fetches releases (`GitHubReleaseProvider`, `OfflinePackageProvider`) |
| `PackageVerifier` | SHA-256 + Ed25519 (sodium) manifest verification; exact inventory; ZIP safety |
| `UpdatePlanner` | Preflight + inbox staging plan (no install mutation) |
| `BackupService` | Verified recovery points (SQLite `VACUUM INTO`; MariaDB `mariadb-dump`) |
| `MaintenanceService` | SecDesk-only maintenance (privileged + web mirror; fail closed) |
| `WriterGate` | Shared/exclusive drain of in-flight writers |
| `UpdateEngine` | Privileged apply pipeline |
| `RollbackService` | Restore recovery point under one held lock |
| `HealthCheckService` | Fresh subprocess as `runtime_user` via `health_check_runner` (or explicit scoped sudo) |
| `ConfigurationMigrator` | Merge new keys; preserve operator settings; set `app.version` |
| `RecoveryJournal` | Durable privileged phase journal |
| `UpdateRepository` | History / last check |

## Trust model

- Authenticity requires **Ed25519 signature** of the canonical manifest **and** matching package SHA-256. A checksum alone is insufficient.
- The **public** verification key is provisioned on each host at `config/keys/secdesk-release.pub` (or `update.public_key_path`). It is never taken from the package.
- The **private** signing key never enters the repository, release ZIP, logs, audit, or browser.
- GitHub tokens are read only from `SECDESK_GITHUB_TOKEN` (or `update.github_token_file`). They must not appear in `config.php`. Downloads never forward credentials to non-`github.com` hosts.

## Signing a release

```bash
# Generate once (store private key offline / in a secrets vault):
php -r '$k=sodium_crypto_sign_keypair(); file_put_contents("secdesk.sk", base64_encode(sodium_crypto_sign_secretkey($k))); file_put_contents("secdesk-release.pub", base64_encode(sodium_crypto_sign_publickey($k)));'

export SECDESK_RELEASE_PRIVATE_KEY_FILE=/secure/secdesk.sk
php bin/sign-release-bundle.php 0.1.0-alpha.3 alpha dist
```

Produces: `SecDesk-<version>.zip`, `.sha256`, `manifest.json`, `manifest.json.sig`.

Manual install packages remain compatible (`bin/build-release-package.php`). Signed update bundles add manifest + signature.

### Pre-release v0.1.0-alpha.3 signature

The GitHub pre-release manifest signature is produced inside `.github/workflows/release-package.yml`. That job generates an Ed25519 key, signs the bundle, verifies it, deletes the private key, and uploads only `ci-release.pub` with the ZIP, checksum, manifest, and signature. The private key is not a workflow artifact, a release asset, or a repository file.

That public key is a build-specific verification key. It is not the long-term update key and must not be copied to `config/keys/secdesk-release.pub`. `update.online_enabled` stays false until the owner generates a key offline, stores the private key outside the repository, and installs the matching public key on each host. The ZIP SHA-256 is the integrity check for a manual install. A signature from this ephemeral key does not authorize online updates.

### Key rotation

1. Generate a new keypair.
2. Install the new public key on every host.
3. Sign subsequent releases with the new private key.
4. Keep the previous public key available until all hosts are rotated.

## Privileged CLI

```bash
# Deploy user — not PHP-FPM, prefer non-root
php bin/update.php status          # read-only
php bin/update.php check [--offline]
php bin/update.php prepare --version=0.1.0-alpha.4 [--offline]
php bin/update.php apply --plan=upd-...
php bin/update.php rollback --confirm [--force]
php bin/update.php recover
```

Emergency path when `vendor/` or config is broken:

```bash
php var/secdesk-update/tools/update-recover.php --root=/path/to/app status
php var/secdesk-update/tools/update-recover.php --root=/path/to/app rollback --confirm
```

- Admin → Updates may check/import/prepare only. Apply runs as the deploy user after independent CLI re-verification.
- Do not execute PHP from unverified packages.
- Manual rollback after a successful update requires `--confirm` (may discard later DB changes).

## Maintenance and OPcache

`public/index.php` serves `public/maintenance.php` when maintenance is enabled (privileged file preferred; web mirror fallback; invalid JSON fails closed). This affects only SecDesk.

After apply on PHP-FPM hosts, reload the pool or reset OPcache so workers load the new files (`systemctl reload php-fpm` / panel equivalent). Document the host-specific step in the deploy runbook; the updater cannot safely signal arbitrary FPM pools.

## Database backup strategy

- **SQLite:** `PRAGMA wal_checkpoint(FULL)` then `VACUUM INTO` only (no live-file-copy fallback). DB/WAL/SHM and updater runtime paths are excluded from storage archives. Connections are closed before restore; integrity is checked afterward.
- **MariaDB:** `mariadb-dump --single-transaction --databases <name>` / restore via `mariadb --one-database` after dropping base tables in the dedicated SecDesk database only. Regex SQL splitting is not used.

## Storage recovery archive policy

`storage.zip` archives **persistent** data only (`StorageBackupPolicy`):

| Include | Exclude (ephemeral) |
| --- | --- |
| `storage/uploads/` (attachments) | `storage/sessions/` (PHP-FPM `0600` session files) |
| `storage/logs/` (retention) | `storage/tmp/`, `temp/`, `cache/`, `caches/` |
| Other non-ephemeral trees | `storage/updates/` (inbox/staging), `storage/install/` |
| | `sess_*` files, `*.tmp` / `*.temp` |

SQLite remains a separate verified artifact (`database.sqlite` via `VACUUM INTO`), never via live copy inside `storage.zip`.

Unreadable **persistent** files fail closed with a diagnostic (no silent skip). Empty persistent storage still produces a valid (possibly entry-light) `storage.zip`. Incomplete recovery dirs are written as `rp-*.partial` and quarantined to `rp-*.failed` on error — never selectable for rollback. Rollback skips any ephemeral zip entries defensively and never resurrects PHP sessions.

## Rollback filesystem metadata and verification

Recovery points store `fs_metadata` (mode incl. setgid, uid/gid, POSIX ACLs via `getfacl`/`setfacl` when present) for managed trees. `vendor/` stores the directory plus autoload entrypoints only; other restored vendor files use dual-identity defaults. Restore applies metadata with fail-closed `chmod`/`chgrp`/`setfacl` verification before success. Missing entries fall back to dual-identity defaults (`0640`/`0750` code deploy:runtime, `0660`/`2770` storage) — never blanket `0644`/`0777`.

Manual rollback, automatic rollback, and standalone `recover` **must** pass `tools/health-check.php` as `update.runtime_user` (scoped sudo / runner) before reporting `rolled_back`. On failure: keep maintenance enabled, journal phase `manual_recovery`, nonzero CLI exit, recovery point retained.

Introduced-file cleanup removes release inventory paths that were not in the trusted pre-update inventory and were not restored from `application.zip`, including hidden paths such as `resources/update/.uat-release-marker`. A `previous_files` entry is trusted only when that path was restored from `application.zip` and the bytes match the recorded SHA-256. Stale entries cannot preserve files that were not actually in the backup. Protected tools (`recovery-engine.php`, `health-check.php`, `secdesk-health-sudoers.almalinux.example`) and host `.user.ini` files are never unlinked by that cleanup.

`var/secdesk-update/installed-inventory.json` is the installed release inventory (outside the application tree). Each recovery point snapshots that file, or records its absence. Rollback, automatic rollback, and crash `recover` publish that snapshot atomically and fail closed if the write or checksum check fails. They do not report `rolled_back` until the inventory matches the restored tree. A snapshot whose hashes do not match the restored tree is reconciled: only matching entries are kept, and a fully stale snapshot is removed (absence) instead of being copied back. Legacy recovery points that have `previous_files` but no `installed_inventory` snapshot use the same reconciliation and are not rewritten from the raw stale map. A `committing` crash window publishes `incoming_files` before it is allowed to become `succeeded`.

`storage/updates/status.json` is synchronized whenever the privileged journal is written from the recovery engine so Admin → Updates shows `rolled_back`, not a stale `succeeded`.

## First upgrade to alpha.3

See `docs/upgrade.md` (alpha.2 → alpha.3 bootstrap: migration 005, config merge, public key, privileged root ownership).
