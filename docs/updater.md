# Updater architecture (0.1.0-alpha.3)

SecDesk updates are private-first: normal operation does not require Internet. Online private GitHub Releases and offline imported bundles share the same verification and installation pipeline.

## Components

| Component | Role |
| --- | --- |
| `ReleaseProvider` | Lists/fetches releases (`GitHubReleaseProvider`, `OfflinePackageProvider`) |
| `PackageVerifier` | SHA-256 + Ed25519 (sodium) manifest verification; ZIP safety |
| `UpdatePlanner` | Preflight + staging plan (no install mutation) |
| `BackupService` | Verified recovery points (code, config, DB, storage) |
| `MaintenanceService` | SecDesk-only maintenance flag (`storage/updates/maintenance.json`) |
| `UpdateEngine` | Privileged apply pipeline |
| `RollbackService` | Restore recovery point |
| `HealthCheckService` | Post-install checks |
| `ConfigurationMigrator` | Merge new keys; preserve operator settings; set `app.version` |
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

### Key rotation

1. Generate a new keypair.
2. Install the new public key on every host.
3. Sign subsequent releases with the new private key.
4. Keep the previous public key available until all hosts are rotated.

## Privileged CLI

```bash
php bin/update.php status
php bin/update.php check [--offline]
php bin/update.php prepare --version=0.1.0-alpha.4 [--offline]
php bin/update.php apply --plan=upd-...
php bin/update.php rollback [--force]
php bin/update.php recover
```

- PHP-FPM must **not** write application code and must **not** receive sudo.
- Admin → Updates may check/import/prepare only. Apply runs as the deploy user after independent CLI re-verification (TOCTOU resistant staging copies).
- Do not execute PHP from unverified packages.

## Maintenance

`public/index.php` serves `public/maintenance.php` when maintenance is enabled. This affects only SecDesk. Recovery instructions remain available via CLI even if application code is mid-replace.

## First upgrade to alpha.3

Alpha.3 introduces the updater. Deploy alpha.3 once via the manual package upgrade (`docs/upgrade.md`), provision the public key, then use the updater for later releases.
