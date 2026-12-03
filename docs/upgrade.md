# Upgrade guide

For releases after 0.1.0-alpha.3 is installed, prefer the signed updater (`docs/updater.md`, Admin → Updates + `bin/update.php`). The first deployment of alpha.3 itself remains a manual package upgrade (this file).

## 0.1.0-alpha.2 → 0.1.0-alpha.3 (manual bootstrap, introduces updater)

Alpha.3 is the first release with the signed updater. Deploy it once with the same preserve rules as alpha.1 → alpha.2 (never replace live `config/config.php`, `storage/`, or `public/.user.ini`; do not re-run the installer). Then:

1. **Copy application files** from the alpha.3 package (rsync excludes as in the alpha.2 section below).
2. **Safe configuration migration** — edit the existing `config/config.php` only:
   - Set `app.version` to `0.1.0-alpha.3`.
   - Merge missing `update` keys from `config/config.example.php` without overwriting other settings. Required keys include `channel`, `online_enabled`, `public_key_path`, `privileged_root` (default `__DIR__ . '/../var/secdesk-update'`), and `drain_seconds`.
   - Never paste GitHub tokens into `config.php`.
3. **Migration 005** — as the deploy user (with DB access):
   ```bash
   php -r 'require "vendor/autoload.php"; $c=require "config/config.php"; $pdo=(new SecDesk\Database\ConnectionFactory())->createFromConfig($c); SecDesk\Database\MigrationManager::fromProjectRoot(__DIR__)->applyPending($pdo, $c["database"]["driver"]); echo SecDesk\Database\MigrationManager::fromProjectRoot(__DIR__)->currentVersion($pdo), "\n";'
   ```
   Expect schema version `5` (`update_history` / last-check tables). Opening Admin → Updates also applies pending migrations safely.
4. **Public key provisioning** — install the Ed25519 public verification key at `config/keys/secdesk-release.pub` (base64). The private signing key must never be placed on the host.
5. **Privileged workspace** — confirm the app is not under a runtime-writable parent (see `docs/updater.md` deployment containment; do not auto-chmod aaPanel `/www/wwwroot`). Then as the deploy user:
   ```bash
   # config: update.runtime_user = PHP-FPM pool user (e.g. secdesk-www)
   # config: update.health_check_allow_sudo = true
   # config: update.health_check_php = '/usr/bin/php'  # matches sudoers
   php bin/update.php provision
   chown -R deploy:www var/secdesk-update
   chmod 750 var/secdesk-update
   chmod 640 var/secdesk-update/writers.lock
   chmod 640 var/secdesk-update/maintenance.json
   chmod 750 var/secdesk-update/tools/*.php
   ```
6. **Health-check sudoers** — install `resources/update/secdesk-health-sudoers.almalinux.example` (see `docs/updater.md` § AlmaLinux). No unrestricted sudo; no generic setuid.
7. Confirm `php bin/update.php status` is read-only, recovery engine exists under `var/secdesk-update/tools/recovery-engine.php`, and later releases use prepare + `php bin/update.php apply --plan=...`.

## 0.1.0-alpha.1 → 0.1.0-alpha.2 (manual)

This release has no in-app updater. Perform a file-level upgrade that **preserves** the live database, `config/config.php`, audit history, `storage/` contents, filesystem ownership/permissions, and aaPanel `public/.user.ini`.

There are **no new schema migrations** in alpha.2. Do not re-run the installer. Do not replace `config/config.php` with `config.example.php`.

### 1. Prepare

1. Download `SecDesk-0.1.0-alpha.2.zip` and `SecDesk-0.1.0-alpha.2.zip.sha256` from the private GitHub pre-release.
2. Verify the checksum on a trusted machine.
3. Put the application into a short maintenance window (stop accepting interactive admin work).
4. Back up at minimum:
   - `config/config.php`
   - `storage/` (entire tree, including SQLite DB / uploads / logs / install lock)
   - `public/.user.ini` (aaPanel)
   - Current filesystem ownership map (`namei -l` / `ls -la` notes)

Example paths (adjust to the host):

```bash
APP=/www/wwwroot/secdesk.marchkov.cz
BACKUP=/root/secdesk-backup-alpha1-$(date -u +%Y%m%dT%H%M%SZ)
mkdir -p "$BACKUP"
cp -a "$APP/config/config.php" "$BACKUP/"
cp -a "$APP/storage" "$BACKUP/storage"
cp -a "$APP/public/.user.ini" "$BACKUP/" 2>/dev/null || true
```

### 2. Stage the new package

```bash
cd /tmp
# upload SecDesk-0.1.0-alpha.2.zip + .sha256 here, then:
sha256sum -c SecDesk-0.1.0-alpha.2.zip.sha256
rm -rf /tmp/SecDesk-0.1.0-alpha.2
unzip -q SecDesk-0.1.0-alpha.2.zip
```

### 3. Copy application files without clobbering live state

Replace code and packaged assets only. **Never** copy over live config, storage, or host `.user.ini`.

```bash
APP=/www/wwwroot/secdesk.marchkov.cz
NEW=/tmp/SecDesk-0.1.0-alpha.2

# Preserve host-managed files
test -f "$APP/config/config.php"
test -d "$APP/storage"
test -f "$APP/storage/install/installed.lock"

rsync -a \
  --exclude 'config/config.php' \
  --exclude 'storage/' \
  --exclude 'public/.user.ini' \
  --exclude '.user.ini' \
  "$NEW/" "$APP/"
```

If `rsync` is unavailable, copy directories individually (`app`, `bin`, `database`, `docs`, `lang`, `public` contents except `.user.ini`, `vendor`, and root docs/`composer.*`), leaving `config/config.php` and `storage/` untouched.

### 4. Update `app.version` in the existing config (do not replace the file)

Edit only the version string inside the live `config/config.php`:

```php
'app' => [
    // ... keep name, env, url, locale, theme, timezone, etc.
    'version' => '0.1.0-alpha.2',
],
```

Optional (only if this host uses a reverse proxy / Cloudflare): add or adjust `security.client_ip.profile` and `security.trusted_proxies` per `docs/deployment.md`. Default private LAN/VPN direct HTTPS needs no proxy keys.

### 5. Restore ownership and confirm aaPanel `open_basedir`

```bash
cd "$APP"
# Example PHP-FPM user on aaPanel:
chown -R www:www .
# Do not loosen permissions beyond the host baseline; preserve existing mode bits where possible.

# Confirm public/.user.ini still points open_basedir at the application root:
# open_basedir=/www/wwwroot/secdesk.marchkov.cz/:/tmp/
# See docs/deployment.md — aaPanel public/.user.ini and open_basedir
```

Reload PHP-FPM after any `.user.ini` change.

### 6. Verify

1. Open the application URL over HTTPS and sign in with an existing administrator account (passwords unchanged).
2. Admin → Database: confirm **Application version** shows `0.1.0-alpha.2` and schema version is unchanged.
3. Admin → Users / Audit: confirm existing users and audit history remain.
4. Confirm `storage/` contents and uploads are intact.
5. Confirm `public/.user.ini` is still the host-managed file (not missing / not reset to DocumentRoot-only `open_basedir`).

### Rollback

Restore the pre-upgrade backup of `config/config.php`, `storage/`, application code tree, and `public/.user.ini`, then reload PHP-FPM. Because alpha.2 adds no schema migrations, rolling back code + config version is sufficient when the backup was taken before the file copy.
