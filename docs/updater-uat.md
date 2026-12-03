# Updater UAT (disposable SQLite)

Feature scope for 0.1.0-alpha.3 is **frozen**. Use a disposable tree only. Do not merge/publish from UAT. Nessus Import is out of scope.

## Host prerequisites (AlmaLinux / dual identity)

| Item | Requirement |
| --- | --- |
| Deploy user | Owns app tree; member of runtime group; **no** unrestricted sudo |
| Runtime user | PHP-FPM pool user (`update.runtime_user`) |
| Health check | Narrow sudoers + `health_check_allow_sudo` (see below) |

### AlmaLinux health-check setup (once, as root)

```bash
APP=/opt/secdesk          # adjust
PHP=/usr/bin/php          # adjust: readlink -f "$(command -v php)"
HEALTH="$APP/var/secdesk-update/tools/health-check.php"

cp /path/to/checkout/resources/update/secdesk-health-sudoers.almalinux.example \
  /etc/sudoers.d/secdesk-health
# Edit Cmnd_Alias to: $PHP $HEALTH *
chmod 440 /etc/sudoers.d/secdesk-health
visudo -cf /etc/sudoers.d/secdesk-health
```

In `config/config.php`:

```php
'update' => [
    'deploy_user' => 'secdesk-deploy',
    'runtime_user' => 'secdesk-www',
    'health_check_allow_sudo' => true,
    'health_check_php' => '/usr/bin/php', // must match sudoers
    'health_check_runner' => null,
    // …
],
```

Probe (as `secdesk-deploy`):

```bash
sudo -n -u secdesk-www -- /usr/bin/php \
  /opt/secdesk/var/secdesk-update/tools/health-check.php \
  --ready /opt/secdesk secdesk-www
# Expect JSON: {"ready":true,"uid":…,"user":"secdesk-www",…}
```

PHPUnit on a dual-identity host without passwordless **root** sudo for chown:

```bash
export SECDESK_ALLOW_INSECURE_INSTALL=1
export SECDESK_CORE_RUNTIME_USER=secdesk-www
export SECDESK_HEALTH_CHECK_ALLOW_SUDO=1
# optional if PHP_BINARY is not the sudoers path:
export SECDESK_HEALTH_CHECK_PHP=/usr/bin/php
composer test -- --exclude-group identity
```

`@group identity` requires passwordless **root** sudo for `DualIdentityLayout` (CI only). Skip it on production-like hosts.

## Prepare fixtures

```bash
export SECDESK_UAT_DEPLOY_USER=secdesk-deploy
export SECDESK_UAT_RUNTIME_USER=secdesk-www
export SECDESK_HEALTH_CHECK_ALLOW_SUDO=1
export SECDESK_HEALTH_CHECK_PHP=/usr/bin/php

php bin/uat-prepare-disposable-update.php
# optional: php bin/uat-prepare-disposable-update.php /tmp/secdesk-uat
```

Defaults when env unset: deploy = process user, runtime = deploy (never auto-`nobody`).

| Path | Purpose |
| --- | --- |
| `install/` | Complete SQLite app at `0.1.0-alpha.3`, provisioned privileged workspace |
| `release/` | Signed synthetic `0.1.0-alpha.4` zip + manifest + signature |
| `install/storage/updates/inbox/import/0.1.0-alpha.4/` | Offline inbox layout ready for `prepare --offline` |
| `keys/secdesk-release.pub` | Matching public key (private key never written) |
| `README.txt` | Command cheatsheet |

Admin login: `UatAdmin` / `UatAdminPassword12!`

## Successful upgrade

```bash
cd var/uat-disposable/install
php bin/update.php provision
php bin/update.php prepare --version=0.1.0-alpha.4 --offline
php bin/update.php apply --plan=upd-0.1.0-alpha.4-<suffix>
php bin/update.php status
test -f docs/UPDATE_MARKER.txt
test -f resources/update/.uat-release-marker
# Recovery point must be deploy-private:
stat -c '%a %U' var/secdesk-update/recovery
# expect 700 secdesk-deploy (not group-readable)
```

PHP-FPM may create `storage/sessions/*` mode `0600` as the runtime user. Those files are **excluded** from `storage.zip`; apply must not fail on them. Unreadable files under `storage/uploads/` (persistent) must still fail closed before mutation.

## Manual rollback after a successful update

```bash
php bin/update.php rollback --confirm
# Expect status rolled_back; HTTP 200; public/index.php group-readable by runtime
# storage/updates/status.json phase must be rolled_back (not stale succeeded)
test ! -e resources/update/.uat-release-marker
test ! -e docs/UPDATE_MARKER.txt
test -f resources/update/recovery-engine.php
test -f resources/update/health-check.php
```

## Automatic rollback (induced post-mutation health failure)

Disposable only. Build/import a signed package that passes extract/install but fails the **post-mutation** runtime health check (for example `app/Application.php` throws from the constructor — see `UpdateBundleFactory::healthFailureFiles` in the test suite).

```bash
# From a known-good alpha.3 disposable install (or re-run uat-prepare):
# Place fail package under storage/updates/inbox/import/<fail-version>/
# (zip + manifest.json + manifest.json.sig; public key already installed)

php bin/update.php prepare --version=<fail-version> --offline
php bin/update.php apply --plan=<plan-id>
```

Expected:

- CLI: `Update failed and was rolled back` (nonzero exit)
- Authoritative journal phase `rolled_back` (not `succeeded`, not silent leave on failed tree)
- `config.app.version` restored to pre-apply version
- Introduced markers absent (`docs/UPDATE_MARKER.txt`, `resources/update/.uat-release-marker` if that package had them)
- Protected tools present: `resources/update/recovery-engine.php`, `resources/update/health-check.php`
- Maintenance disabled after successful automatic rollback
- HTTPS `GET /` → 200 as runtime; SQLite `PRAGMA integrity_check` → `ok`

```bash
php bin/update.php status
# journal.phase == rolled_back
curl -sS -o /dev/null -w '%{http_code}\n' https://your-host/
```

Do **not** treat a health-failure apply that leaves `manual_recovery` as a pass — that means rollback itself failed.

## Crash recovery (interrupt during mutation)

Disposable only. Goal: prove `recover` finishes a crash window without requiring a full re-install.

1. Start from a provisioned disposable install at alpha.3 with a prepared offline plan for alpha.4 (successful marker package).
2. Begin apply, then interrupt **after** backup exists and mutation has started (journal phase `applying`, `migrating`, or `health`), for example:

```bash
php bin/update.php prepare --version=0.1.0-alpha.4 --offline
# In one shell, start apply; in another, hard-kill when journal shows a mutating phase:
php bin/update.php apply --plan=upd-0.1.0-alpha.4-<suffix> &
sleep 2
kill -9 $!
# Or: power-off the LXC / stop PHP mid-apply once var/secdesk-update/journal.json lists
# phase applying|migrating|health and recovery_id is set.
```

3. Confirm crash window:

```bash
php bin/update.php status
# phase is a mutating value; recovery_id / recovery_path set; maintenance may be enabled
ls -la var/secdesk-update/recovery/rp-*
```

4. Recover:

```bash
php bin/update.php recover
php bin/update.php status
```

Expected:

- Pre-mutation failures (`draining` / `backup` / `failed_before_backup`): cleared toward idle; no tree mutation required
- Mid-mutation (`applying` / `migrating` / `health` / `failed_needs_rollback`): restore from recovery point; final phase `rolled_back` (or completed commit window → `succeeded` only for `committing`)
- Nonzero exit and `manual_recovery` if restore/health fails — keep maintenance on; retain the recovery point
- After a clean restore path: HTTPS 200, runtime-readable `public/index.php`, no leftover `resources/update/.uat-release-marker` from a partial apply, tools intact

```bash
test -f resources/update/recovery-engine.php
test ! -e resources/update/.uat-release-marker
curl -sS -o /dev/null -w '%{http_code}\n' https://your-host/
```

## MariaDB

Disabled until verified (`SECDESK_ALLOW_MARIADB_UPDATE=1` on a disposable host only).

## Dispose

```bash
rm -rf var/uat-disposable
```
