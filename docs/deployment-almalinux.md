# Clean deployment — AlmaLinux 10, Caddy, PHP-FPM 8.5, SQLite

Use this for a fresh Oracle Cloud (or other) AlmaLinux 10 VPS. It installs the portable release ZIP. Do not clone Git on the server and do not run Composer there. The ZIP already contains production Composer dependencies (`composer install --no-dev`); PHPUnit, PHPStan, and PHPCS are not in the archive.

Nothing in this document is a deployment. Apply it only on a host the owner has chosen.

## What the ZIP is

`SecDesk-<version>.zip` extracts to `SecDesk-<version>/` with forward-slash paths. It includes application code, `public/`, migrations, `resources/update/` (recovery engine, health check, sudoers example), `storage/` placeholders, and `vendor/`. It does not include `tests/`, `.github/`, `config/config.php`, `.git`, `bin/build-release-package.php`, or the disposable UAT helpers.

Before copying the archive, verify it:

```bash
sha256sum -c SecDesk-<version>.zip.sha256
```

## Target layout

| Item | Value |
| --- | --- |
| OS | AlmaLinux 10, x86_64 or aarch64, SELinux **enforcing** |
| App root | `/opt/secdesk` (parent of `public/`) |
| Web root | `/opt/secdesk/public` |
| TLS | Caddy on 443 for the public hostname. PHP-FPM is a Unix socket only |
| PHP | 8.5 CLI and php-fpm, same absolute binary in sudoers and the pool |
| Database | SQLite file under `/opt/secdesk/storage/database/` |
| Deploy user | `secdesk-deploy` (owns code, runs updater, no unrestricted sudo) |
| Runtime user | `secdesk-www` (PHP-FPM pool only) |
| Privileged updater | `/opt/secdesk/var/secdesk-update` (deploy-owned, not under `storage/`) |

`secdesk-deploy` is a member of group `secdesk-www` so mode `0640` / `0750` is group-readable by PHP-FPM and `chgrp` works. PHP-FPM must not own the app root and must not be able to write code, `config/config.php`, or `var/secdesk-update`.

## Packages

Confirm the OS and SELinux mode, then install Caddy, `unzip`, PHP 8.5, and the extensions SecDesk loads (`pdo`, `pdo_sqlite`, `mbstring`, `openssl`, `json`, `sodium`, `zip`). Use AppStream or Remi. Do not enable a second PHP binary that disagrees with `/usr/bin/php`.

```bash
cat /etc/almalinux-release
getenforce   # Enforcing
php -v       # PHP 8.5.x
php -m | grep -E 'pdo_sqlite|sodium|zip|mbstring|openssl'
command -v caddy
readlink -f "$(command -v php)"
```

Open only HTTP and HTTPS in firewalld and in the Oracle Cloud security list. Do not publish port 9000 or any TCP FastCGI port.

```bash
firewall-cmd --permanent --add-service=http
firewall-cmd --permanent --add-service=https
firewall-cmd --reload
```

## Identities

```bash
groupadd --system secdesk-www
useradd --system --gid secdesk-www --home-dir /opt/secdesk --shell /sbin/nologin secdesk-www
useradd --system --gid secdesk-www --home-dir /opt/secdesk --shell /sbin/nologin secdesk-deploy
id secdesk-deploy   # groups must include secdesk-www
```

`secdesk-deploy` has no general sudo. The only sudoers entry is the health-check command below.

## Install the ZIP

```bash
install -d -o secdesk-deploy -g secdesk-www -m 0750 /opt/secdesk
sudo -u secdesk-deploy unzip -q /path/to/SecDesk-<version>.zip -d /tmp
sudo -u secdesk-deploy cp -a /tmp/SecDesk-<version>/. /opt/secdesk/
rm -rf /tmp/SecDesk-<version>
```

Use `unzip` (the release ZIP is a normal archive with forward-slash names). Do not use a Windows `Compress-Archive` build. Apply the restrictive modes in the next block immediately after extraction, before Caddy or PHP-FPM is pointed at the tree. The ZIP itself is not a permission policy.

Ownership and modes (deploy owner, runtime group, no world access):

```bash
chown -R secdesk-deploy:secdesk-www /opt/secdesk
find /opt/secdesk -type d -exec chmod 0750 {} +
find /opt/secdesk -type f -exec chmod 0640 {} +
find /opt/secdesk/storage -type d -exec chmod 2770 {} +
find /opt/secdesk/storage -type f -exec chmod 0660 {} +
chmod 0750 /opt/secdesk /opt/secdesk/bin /opt/secdesk/bin/generate-setup-token.php \
  /opt/secdesk/bin/update.php
install -d -o secdesk-deploy -g secdesk-www -m 2750 /opt/secdesk/var
```

Code and `config/` stay group-readable, not group-writable. `storage/` is the runtime-writable area (setgid `2770`). `var/secdesk-update/recovery/` is tightened to `0700` / `0600` by the updater and must not be group-readable.

Caddy is not in group `secdesk-www`, so mode `0750` hides `public/` from it. Grant Caddy read and directory traversal on the public tree only, plus execute on the application root so it can reach that tree. Do not grant Caddy write, and do not grant it access to `config/`, `storage/`, or `var/`.

```bash
setfacl -m u:caddy:x /opt/secdesk
setfacl -R -m u:caddy:rX /opt/secdesk/public
setfacl -R -d -m u:caddy:rX /opt/secdesk/public
```

## SELinux

Leave enforcing on. Label the tree so the PHP-FPM domain can read the application and write only `storage/`:

```bash
semanage fcontext -a -t httpd_sys_content_t '/opt/secdesk(/.*)?'
semanage fcontext -a -t httpd_sys_rw_content_t '/opt/secdesk/storage(/.*)?'
restorecon -Rv /opt/secdesk
```

Do not label `var/secdesk-update` as writable by httpd. DAC already stops the runtime user; the content type keeps PHP-FPM from writing the privileged workspace if a mode is ever wrong.

If Caddy is confined (`ps -eZ | grep caddy` shows `caddy_t`), allow it to connect to the php-fpm socket and read `public/`. If the packaged Caddy runs unconfined, the socket mode below is the access control. Do not `setenforce 0`. If `audit.log` denies a specific PHP operation, allow that denial only (`audit2allow` for the one AVC), then `restorecon` again.

## PHP-FPM pool

`/etc/php-fpm.d/secdesk.conf` (adjust the listen path if the distro uses a different run directory):

```ini
[secdesk]
user = secdesk-www
group = secdesk-www
listen = /run/php-fpm/secdesk.sock
listen.owner = secdesk-www
listen.group = caddy
listen.mode = 0660
pm = ondemand
pm.max_children = 2
pm.process_idle_timeout = 10s
php_admin_value[open_basedir] = /opt/secdesk/:/tmp/
php_admin_value[expose_php] = Off
```

On a 1 GB VPS use two ondemand workers, not a static or dynamic pool. Also set `expose_php = Off` in the main `php.ini` used by both CLI and FPM so responses do not advertise the PHP version. Confirm with `curl -sI https://secdesk.example.com/login` that there is no `X-Powered-By` header.

`open_basedir` must be the application root, not `public/` alone. PHP has to read `config/`, `vendor/`, `app/`, and write `storage/`. Reload, then confirm the socket group is `caddy` and the mode is `0660`.

```bash
systemctl enable --now php-fpm
systemctl reload php-fpm
```

## Caddy

`/etc/caddy/Caddyfile`:

```caddyfile
secdesk.example.com {
    root * /opt/secdesk/public
    encode gzip
    header {
        -Server
    }
    # Until the installer lock exists, answer /install only for a trusted client.
    # Replace the placeholder with that client's address. Remove this matcher after install.
    @install path /install*
    handle @install {
        @trusted remote_ip 198.51.100.10
        handle @trusted {
            php_fastcgi unix//run/php-fpm/secdesk.sock
        }
        respond 403
    }
    php_fastcgi unix//run/php-fpm/secdesk.sock
    file_server
    log {
        output file /var/log/caddy/secdesk.log
    }
}
```

`198.51.100.10` is documentation range TEST-NET-2. It is not a deployment address. The installer matcher is temporary: delete the `handle /install*` block after `storage/install/installed.lock` exists and reload Caddy. Do not leave the installer reachable from the whole Internet while `config/config.php` is still absent.

`root` is `public/`. Caddy's `php_fastcgi` sets `HTTPS=on` for this HTTPS site and passes the client address as `REMOTE_ADDR`. SecDesk then keeps the default client-IP profile `direct` and an empty `trusted_proxies` list. After the first login, confirm the audit row shows the browser address. If it shows `127.0.0.1`, Caddy did not pass the client address: set `client_ip.profile` to `generic_proxy`, `trusted_proxies` to `127.0.0.1`, and `trusted_proxy_headers` to `X-Forwarded-For` only. Do not enable that profile while `REMOTE_ADDR` is already the browser.

```bash
systemctl enable --now caddy
systemctl reload caddy
```

## Installer

HTTPS is required before the installer shows or accepts the setup token. Do not set `SECDESK_ALLOW_INSECURE_INSTALL` on this host.

```bash
sudo -u secdesk-deploy php /opt/secdesk/bin/generate-setup-token.php
```

PHP-FPM cannot create `config/config.php` while `config/` is mode `2750`. For the duration of the wizard only, let the runtime user write that directory and label it writable by httpd. Restore the restrictive mode and the content label as soon as the wizard finishes. Do not leave `config/` writable.

```bash
chmod 2770 /opt/secdesk/config
chcon -t httpd_sys_rw_content_t /opt/secdesk/config
```

Open `https://secdesk.example.com/install` from the trusted client address, paste the token once, and finish the wizard:

- Application URL: `https://secdesk.example.com`
- Database: SQLite, path `/opt/secdesk/storage/database/secdesk.sqlite` (must stay under `storage/`)
- Administrator password: at least 12 characters, no default
- Locale `cs` and theme dark unless the owner chooses otherwise

The wizard writes `config/config.php` as mode `0640`, runs migrations, creates the admin, then writes `storage/install/installed.lock` and removes the setup token. `/install` then redirects to login.

In the written `config/config.php`, set the updater identities before the first privileged provision. Leave online updates off until a release key is provisioned out of band. Do not put a GitHub token in `config.php`.

```php
'update' => [
    'channel' => 'alpha',
    'online_enabled' => false,
    'public_key_path' => __DIR__ . '/keys/secdesk-release.pub',
    'privileged_root' => '/opt/secdesk/var/secdesk-update',
    'drain_seconds' => 15,
    'deploy_user' => 'secdesk-deploy',
    'runtime_user' => 'secdesk-www',
    'health_check_allow_sudo' => true,
    'health_check_php' => '/usr/bin/php',
    'health_check_runner' => null,
],
```

`security.require_https` and `security.cookie_secure` stay true. `security.client_ip.profile` stays `direct` unless the audit check above proved PHP only sees loopback.

Set `update.privileged_root` to the absolute directory `/opt/secdesk/var/secdesk-update`. Do not leave a `..` segment in that value. `online_enabled` stays `false` until a public verification key is installed out of band.

Immediately after the wizard, remove the temporary write grant and the installer source restriction:

```bash
chown -R secdesk-deploy:secdesk-www /opt/secdesk/config
chmod 2750 /opt/secdesk/config
chmod 0640 /opt/secdesk/config/config.php
restorecon -Rv /opt/secdesk/config /opt/secdesk/storage
```

Then delete the Caddy `handle /install*` block and `systemctl reload caddy`. `config/` must again be group-readable and not writable by `secdesk-www`.

## Health-check sudoers

Edit `resources/update/secdesk-health-sudoers.almalinux.example` so `Cmnd_Alias` is the absolute PHP and the privileged script, then install it as root:

```bash
PHP=/usr/bin/php
HEALTH=/opt/secdesk/var/secdesk-update/tools/health-check.php
# After provision creates $HEALTH:
install -o root -g root -m 0440 \
  /opt/secdesk/resources/update/secdesk-health-sudoers.almalinux.example \
  /etc/sudoers.d/secdesk-health
visudo -cf /etc/sudoers.d/secdesk-health
```

Provision and probe as the deploy user (passwordless, and only this command):

```bash
sudo -u secdesk-deploy php /opt/secdesk/bin/update.php provision
sudo -u secdesk-deploy sudo -n -u secdesk-www -- /usr/bin/php \
  /opt/secdesk/var/secdesk-update/tools/health-check.php \
  --ready /opt/secdesk secdesk-www
sudo -u secdesk-deploy sudo -n -u secdesk-www -- /usr/bin/php \
  /opt/secdesk/var/secdesk-update/tools/health-check.php \
  /opt/secdesk 0.1.0-alpha.3 5 secdesk-www
```

The sudoers file allows those two argument shapes only: exact `--ready <app-root> <runtime-user>`, and `<app-root> <version-token> <schema-integer> <runtime-user>`. It must not end the script path with an unrestricted `*`. Expect `ready: true` and the uid of `secdesk-www` from the first command. The second command is the full runtime health check (8 checks on the accepted host, schema 5). `provision` copies the recovery engine into `var/secdesk-update/tools/` and creates `writers.lock` mode `0640`. PHP-FPM reads that lock; it must not be able to write the privileged root. Ancestors of `/opt/secdesk` must not be writable by `secdesk-www` (a `0755` directory owned by the runtime user is rejected).

## Checks before real use

- `curl -fsS -o /dev/null -w '%{http_code}\n' https://secdesk.example.com/login` returns 200.
- `https://secdesk.example.com/config/config.php` and `https://secdesk.example.com/storage/` are not served.
- `getenforce` is still Enforcing.
- `ls -l /opt/secdesk/config/config.php` is `secdesk-deploy secdesk-www` and mode `640`.
- `namei -l /opt/secdesk` shows no directory writable by `secdesk-www`.
- SQLite: `sudo -u secdesk-www php -r 'var_export((new PDO("sqlite:/opt/secdesk/storage/database/secdesk.sqlite"))->query("PRAGMA integrity_check")->fetchColumn());'` prints `ok`.
- Login, then logout. The audit client address matches the browser.

The clean-install procedure above was accepted on Oracle Cloud Always Free (AlmaLinux 10.3, PHP 8.5.13, Caddy 2.10.2, SQLite 3.46.1, SELinux Enforcing, public HTTPS). That acceptance covers deployment, installer, login, filesystem isolation, SQLite integrity, updater provisioning, runtime readiness, the 8/8 health check, the restricted sudoers file, and HTTP protection of config and storage. It does not cover Apply, Rollback, or crash recovery. Those remain disposable-tree exercises (`docs/updater-uat.md`). Do not publish a GitHub Release from the host, and do not deploy a release automatically.
