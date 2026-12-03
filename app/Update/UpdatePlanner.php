<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Preflight + plan construction. Failed preflight must not mutate the install.
 * Web prepare stages into the untrusted inbox; CLI apply copies into exclusive trusted staging.
 *
 * @phpstan-type Plan array{
 *   id:string,
 *   version:string,
 *   channel:string,
 *   source:string,
 *   inbox_package:string,
 *   inbox_manifest:string,
 *   inbox_signature:string,
 *   package_sha256:string,
 *   schema_version:int,
 *   package_bytes:int,
 *   created_at:string,
 *   status:string
 * }
 */
final class UpdatePlanner
{
    public function __construct(
        private readonly UpdatePaths $paths,
        private readonly PackageVerifier $verifier,
        private readonly VersionComparator $versions = new VersionComparator(),
    ) {
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public function preflight(
        array $config,
        ?int $packageBytes = null,
        ?ReleaseManifest $manifest = null,
        bool $checkLockAvailability = true,
    ): array {

        $errors = [];
        if (version_compare(PHP_VERSION, '8.4.0', '<')) {
            $errors[] = 'PHP 8.4+ is required.';
        }
        foreach (['json', 'mbstring', 'openssl', 'pdo', 'sodium', 'zip'] as $ext) {
            if (!extension_loaded($ext)) {
                $errors[] = 'Missing PHP extension: ' . $ext;
            }
        }
        $required = $this->estimateDiskRequirement($packageBytes);
        $free = @disk_free_space($this->paths->root());
        $privFree = @disk_free_space($this->paths->privilegedRoot());
        if ($free !== false && $free < $required) {
            $errors[] = 'Insufficient disk space on application volume (need ~' . $this->formatBytes($required) . ').';
        }
        if ($privFree !== false && $privFree < $required) {
            $errors[] = 'Insufficient disk space on privileged update volume.';
        }
        foreach (['app', 'bin', 'config', 'public', 'storage', 'vendor', 'resources'] as $dir) {
            $path = $this->paths->root() . '/' . $dir;
            if (!is_dir($path)) {
                $errors[] = 'Missing application path: ' . $dir;
            }
        }
        if (!is_readable($this->paths->root() . '/config/config.php')) {
            $errors[] = 'config/config.php is not readable.';
        }
        $key = $this->paths->publicKeyPath($config);
        if (!is_readable($key) || is_link($key)) {
            $errors[] = 'Release public key is not provisioned: ' . $key;
        }
        if (!is_file($this->paths->writersLockPath()) || !is_file($this->paths->toolsRoot() . '/recovery-engine.php')) {
            $errors[] = 'Privileged updater workspace is not provisioned (run: php bin/update.php provision).';
        } elseif (!is_dir($this->paths->backupRoot()) || !is_writable($this->paths->backupRoot())) {
            $errors[] = 'Backup destination is missing or not writable.';
        }
        $driver = (string) ($config['database']['driver'] ?? 'sqlite');
        if ($driver === 'mariadb') {
            $allow = getenv('SECDESK_ALLOW_MARIADB_UPDATE');
            if (!is_string($allow) || ($allow !== '1' && strcasecmp($allow, 'true') !== 0)) {
                $errors[] = 'MariaDB updater execution is disabled until verified (set SECDESK_ALLOW_MARIADB_UPDATE=1 to override).';
            }
        }
        try {
            if (PrivilegedWorkspace::isProvisioned($this->paths->privilegedRoot())) {
                (new PrivilegedWorkspace($this->paths, $config))->assertWorkspaceHardened();
            }
        } catch (\Throwable $e) {
            $errors[] = 'Deployment containment failed: ' . $e->getMessage();
        }
        try {
            (new HealthCheckService(
                $this->paths->root(),
                $this->paths->privilegedRoot(),
                $config
            ))->assertReady($config);
        } catch (\Throwable $e) {
            $errors[] = 'Health-check prerequisites failed: ' . $e->getMessage();
        }
        $version = (string) ($config['app']['version'] ?? '');
        try {
            $this->versions->compare($version, $version);
        } catch (\Throwable) {
            $errors[] = 'Installed application version is invalid.';
        }
        if ($manifest !== null) {
            $minPhp = $manifest->compatibility['min_php'] ?? null;
            if (is_string($minPhp) && version_compare(PHP_VERSION, $minPhp, '<')) {
                $errors[] = 'PHP version below signed compatibility.min_php.';
            }
        }
        if ($checkLockAvailability) {
            try {
                // Detect existing exclusive lock without holding it permanently.
                // Skip when caller already holds the lock (applyLocked): a second open+LOCK_NB fails on Linux.
                $lockPath = $this->paths->lockPath();
                if (is_file($lockPath)) {
                    $probe = fopen($lockPath, 'c+');
                    if (is_resource($probe)) {
                        if (!flock($probe, LOCK_EX | LOCK_NB)) {
                            $errors[] = 'An update lock is already held.';
                        } else {
                            flock($probe, LOCK_UN);
                        }
                        fclose($probe);
                    }
                }
            } catch (\Throwable) {
                // ignore probe failures; apply will enforce
            }
        }
        return $errors;
    }

    /**
     * Stage into the web-writable inbox. Privileged apply must re-copy and re-verify.
     *
     * @param array<string, mixed> $config
     * @return Plan
     */
    public function prepareFromBundle(
        array $config,
        string $package,
        string $manifest,
        string $signature,
        string $source,
        bool $allowDowngrade = false,
    ): array {
        $packageBytes = filesize($package);
        $packageBytes = is_int($packageBytes) ? $packageBytes : 0;
        $errors = $this->preflight($config, $packageBytes);
        if ($errors !== []) {
            throw new RuntimeException('Preflight failed: ' . implode(' ', $errors));
        }
        $installed = (string) ($config['app']['version'] ?? '');
        $channel = ReleaseChannel::normalize((string) ($config['update']['channel'] ?? 'stable'));
        $verified = $this->verifier->verifyBundle(
            $package,
            $manifest,
            $signature,
            $installed,
            $channel,
            $allowDowngrade
        );
        $manifestObj = $verified['manifest'];
        $compatErrors = $this->preflight($config, $packageBytes, $manifestObj);
        if ($compatErrors !== []) {
            throw new RuntimeException('Preflight failed: ' . implode(' ', $compatErrors));
        }

        $id = 'upd-' . preg_replace('/[^A-Za-z0-9.\-]+/', '-', $manifestObj->version)
            . '-' . bin2hex(random_bytes(4));
        PathGuard::assertPlanId($id);
        $stage = $this->paths->planInboxDir($id);
        PathGuard::assertSafeDirectory($stage, true, 0750);
        $stagedPackage = $stage . '/package.zip';
        $stagedManifest = $stage . '/manifest.json';
        $stagedSignature = $stage . '/manifest.json.sig';
        PathGuard::exclusiveCopy($package, $stagedPackage);
        PathGuard::exclusiveCopy($manifest, $stagedManifest);
        PathGuard::exclusiveCopy($signature, $stagedSignature);
        // Re-verify inbox copies (still untrusted for privileged apply).
        $this->verifier->verifyBundle(
            $stagedPackage,
            $stagedManifest,
            $stagedSignature,
            $installed,
            $channel,
            $allowDowngrade
        );
        return [
            'id' => $id,
            'version' => $manifestObj->version,
            'channel' => $manifestObj->channel,
            'source' => $source,
            'inbox_package' => $stagedPackage,
            'inbox_manifest' => $stagedManifest,
            'inbox_signature' => $stagedSignature,
            // Legacy keys kept for transitional callers; apply must ignore these for trust.
            'package' => $stagedPackage,
            'manifest' => $stagedManifest,
            'signature' => $stagedSignature,
            'package_sha256' => $verified['package_sha256'],
            'schema_version' => $manifestObj->schemaVersion,
            'package_bytes' => $packageBytes,
            'created_at' => gmdate('c'),
            'status' => 'prepared',
        ];
    }

    private function estimateDiskRequirement(?int $packageBytes): int
    {
        $base = 150 * 1024 * 1024;
        if ($packageBytes === null || $packageBytes <= 0) {
            return $base;
        }
        // Package + extract + application backup zip + storage zip headroom.
        return max($base, ($packageBytes * 6) + (100 * 1024 * 1024));
    }

    private function formatBytes(int $bytes): string
    {
        return (string) (int) ceil($bytes / (1024 * 1024)) . ' MiB';
    }
}
