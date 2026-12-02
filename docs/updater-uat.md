# Updater UAT (disposable SQLite)

Feature scope for 0.1.0-alpha.3 is **frozen**. Use a disposable tree only. Do not merge/publish from UAT. Nessus Import is out of scope.

## Prepare fixtures

From a developer checkout with `composer install` (dev deps OK for tooling):

```bash
php bin/uat-prepare-disposable-update.php
# optional: php bin/uat-prepare-disposable-update.php /tmp/secdesk-uat
```

Creates `var/uat-disposable/` (or the path you pass):

| Path | Purpose |
| --- | --- |
| `install/` | Complete SQLite app at `0.1.0-alpha.3`, provisioned privileged workspace |
| `release/` | Signed synthetic `0.1.0-alpha.4` zip + manifest + signature |
| `install/storage/updates/inbox/import/0.1.0-alpha.4/` | Offline inbox layout ready for `prepare --offline` |
| `keys/secdesk-release.pub` | Matching public key (private key never written) |
| `README.txt` | Command cheatsheet |

Admin login for the disposable install: `UatAdmin` / `UatAdminPassword12!`

## Successful upgrade

```bash
cd var/uat-disposable/install
php bin/update.php provision
php bin/update.php prepare --version=0.1.0-alpha.4 --offline
# Note plan.id from JSON stdout
php bin/update.php apply --plan=upd-0.1.0-alpha.4-<suffix>
php bin/update.php status
test -f docs/UPDATE_MARKER.txt
test -f resources/update/.uat-release-marker
```

## Forced failure and recovery

1. Build or import a signed package whose `app/Application.php` throws in the constructor (see `UpdateBundleFactory::healthFailureFiles` pattern in tests).
2. Place it under `storage/updates/inbox/import/<version>/` with `SecDesk-<version>.zip`, `manifest.json`, `manifest.json.sig`.
3. Run:

```bash
php bin/update.php prepare --version=<fail-version> --offline
php bin/update.php apply --plan=<plan-id>
```

Expected: `Update failed and was rolled back`. Confirm `app/Application.php` and `config.app.version` restored.

4. If the journal is stuck mid-apply:

```bash
php bin/update.php recover
```

5. Manual rollback after a **successful** update:

```bash
php bin/update.php rollback --confirm
```

## MariaDB

MariaDB apply/rollback remains **disabled** until verified:

```text
MariaDB apply/rollback is disabled until verified on a disposable host.
```

Override only on a disposable host: `SECDESK_ALLOW_MARIADB_UPDATE=1`.

## Dispose

```bash
rm -rf var/uat-disposable
```
