<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;
use SecDesk\Database\MigrationManager;
use SecDesk\Services\ReleasePackageBuilder;

/**
 * Builds a signed update bundle: package ZIP + canonical manifest.json + Ed25519 signature.
 */
final class ReleaseBundleBuilder
{
    public function __construct(
        private readonly ReleasePackageBuilder $packages = new ReleasePackageBuilder(),
    ) {
    }

    /**
     * @return array{
     *   zip:string,
     *   sha256:string,
     *   manifest:string,
     *   signature:string,
     *   public_key_b64:string
     * }
     */
    public function buildSigned(
        string $projectRoot,
        string $version,
        string $channel,
        string $outputDir,
        string $privateKeyBinary,
        ?string $createdAt = null,
    ): array {
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new RuntimeException('ext-sodium is required to sign release bundles.');
        }
        if (strlen($privateKeyBinary) !== \SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Invalid Ed25519 secret key length.');
        }

        $built = $this->packages->build($projectRoot, $version, $outputDir);
        $files = $this->inventoryFromZip($built['zip'], $version);
        $schema = $this->maxSchemaVersion($projectRoot);
        $manifest = new ReleaseManifest(
            appId: ReleaseManifest::APP_ID,
            version: $version,
            channel: ReleaseChannel::normalize($channel),
            packageSha256: $built['sha256'],
            schemaVersion: $schema,
            files: $files,
            compatibility: [
                'min_php' => '8.4.0',
                'extensions' => ['json', 'mbstring', 'openssl', 'pdo', 'sodium', 'zip'],
            ],
            createdAt: $createdAt ?? gmdate('c'),
        );
        $canonical = $manifest->canonicalJson();
        $signature = \sodium_crypto_sign_detached($canonical, $privateKeyBinary);
        $manifestPath = $outputDir . DIRECTORY_SEPARATOR . 'manifest.json';
        $signaturePath = $outputDir . DIRECTORY_SEPARATOR . 'manifest.json.sig';
        if (file_put_contents($manifestPath, $canonical) === false) {
            throw new RuntimeException('Unable to write manifest.json');
        }
        if (file_put_contents($signaturePath, base64_encode($signature)) === false) {
            throw new RuntimeException('Unable to write manifest signature');
        }
        $pk = \sodium_crypto_sign_publickey_from_secretkey($privateKeyBinary);
        return [
            'zip' => $built['zip'],
            'sha256' => $built['sha256'],
            'manifest' => $manifestPath,
            'signature' => $signaturePath,
            'public_key_b64' => base64_encode($pk),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function inventoryFromZip(string $zipPath, string $version): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Unable to open package for inventory.');
        }
        $prefix = 'SecDesk-' . $version . '/';
        $files = [];
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name) || str_ends_with($name, '/')) {
                    continue;
                }
                if (!str_starts_with($name, $prefix)) {
                    continue;
                }
                $relative = substr($name, strlen($prefix));
                if ($relative === '') {
                    continue;
                }
                $contents = $zip->getFromIndex($i);
                if (!is_string($contents)) {
                    throw new RuntimeException('Unable to read ZIP entry for hashing.');
                }
                $files[$relative] = hash('sha256', $contents);
            }
        } finally {
            $zip->close();
        }
        ksort($files);
        return $files;
    }

    private function maxSchemaVersion(string $projectRoot): int
    {
        $manager = MigrationManager::fromProjectRoot($projectRoot);
        $max = 0;
        foreach ($manager->loadMigrations('sqlite') as $migration) {
            $max = max($max, (int) $migration['version']);
        }
        return $max;
    }
}
