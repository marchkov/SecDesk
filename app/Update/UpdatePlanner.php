<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Preflight + plan construction. Failed preflight must not mutate the install.
 *
 * @phpstan-type Plan array{
 *   id:string,
 *   version:string,
 *   channel:string,
 *   source:string,
 *   package:string,
 *   manifest:string,
 *   signature:string,
 *   package_sha256:string,
 *   schema_version:int,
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
    public function preflight(array $config, ?string $backupDestination = null): array
    {
        $errors = [];
        if (version_compare(PHP_VERSION, '8.4.0', '<')) {
            $errors[] = 'PHP 8.4+ is required.';
        }
        foreach (['json', 'mbstring', 'openssl', 'pdo', 'sodium', 'zip'] as $ext) {
            if (!extension_loaded($ext)) {
                $errors[] = 'Missing PHP extension: ' . $ext;
            }
        }
        $free = @disk_free_space($this->paths->root());
        if ($free !== false && $free < 100 * 1024 * 1024) {
            $errors[] = 'Insufficient disk space (need at least 100 MiB free).';
        }
        foreach (['app', 'bin', 'config', 'public', 'storage', 'vendor'] as $dir) {
            $path = $this->paths->root() . '/' . $dir;
            if (!is_dir($path)) {
                $errors[] = 'Missing application path: ' . $dir;
            }
        }
        if (!is_readable($this->paths->root() . '/config/config.php')) {
            $errors[] = 'config/config.php is not readable.';
        }
        $key = $this->paths->publicKeyPath($config);
        if (!is_readable($key)) {
            $errors[] = 'Release public key is not provisioned: ' . $key;
        }
        $backupRoot = $backupDestination ?? $this->paths->backupRoot();
        if (!is_dir($backupRoot) && !@mkdir($backupRoot, 0750, true) && !is_dir($backupRoot)) {
            $errors[] = 'Backup destination is not writable.';
        } elseif (!is_writable($backupRoot)) {
            $errors[] = 'Backup destination is not writable.';
        }
        $version = (string) ($config['app']['version'] ?? '');
        try {
            $this->versions->compare($version, $version);
        } catch (\Throwable) {
            $errors[] = 'Installed application version is invalid.';
        }
        return $errors;
    }

    /**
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
        $errors = $this->preflight($config);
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
        $id = 'upd-' . preg_replace('/[^A-Za-z0-9.\-]+/', '-', $manifestObj->version)
            . '-' . bin2hex(random_bytes(4));
        $stage = $this->paths->stagingRoot() . '/' . $id;
        if (!mkdir($stage, 0750, true) && !is_dir($stage)) {
            throw new RuntimeException('Unable to create staging directory.');
        }
        $stagedPackage = $stage . '/package.zip';
        $stagedManifest = $stage . '/manifest.json';
        $stagedSignature = $stage . '/manifest.json.sig';
        foreach (
            [
                $package => $stagedPackage,
                $manifest => $stagedManifest,
                $signature => $stagedSignature,
            ] as $src => $dst
        ) {
            if (!copy($src, $dst)) {
                throw new RuntimeException('Unable to stage verified artifacts.');
            }
            chmod($dst, 0640);
        }
        // Re-verify staged copies to mitigate TOCTOU / replacement races before recording the plan.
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
            'package' => $stagedPackage,
            'manifest' => $stagedManifest,
            'signature' => $stagedSignature,
            'package_sha256' => $verified['package_sha256'],
            'schema_version' => $manifestObj->schemaVersion,
            'created_at' => gmdate('c'),
            'status' => 'prepared',
        ];
    }
}
