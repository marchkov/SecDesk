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

## Forced failure and recovery

1. Import a signed package whose `app/Application.php` throws in the constructor.
2. Place under `storage/updates/inbox/import/<version>/`.
3. Run:

```bash
php bin/update.php prepare --version=<fail-version> --offline
php bin/update.php apply --plan=<plan-id>
```

Expected: `Update failed and was rolled back`.

```bash
php bin/update.php recover
php bin/update.php rollback --confirm   # after a successful update only
# Expect rolled_back; HTTP 200; public/index.php group-readable by runtime (not 0600 deploy:deploy)
# storage/updates/status.json phase must be rolled_back (not stale succeeded)
```

## MariaDB

Disabled until verified (`SECDESK_ALLOW_MARIADB_UPDATE=1` on a disposable host only).

## Dispose

```bash
rm -rf var/uat-disposable
```
