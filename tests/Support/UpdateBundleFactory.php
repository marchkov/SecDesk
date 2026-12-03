<?php

declare(strict_types=1);

namespace SecDesk\Tests\Support;

use SecDesk\Update\ReleaseChannel;
use SecDesk\Update\ReleaseManifest;
use ZipArchive;

/**
 * Builds ephemeral minimal signed bundles for updater tests (no full composer package).
 */
final class UpdateBundleFactory
{
    /**
     * @param array<string, string> $files relative => contents
     * @return array{
     *   secret:string,
     *   public:string,
     *   public_b64:string,
     *   zip:string,
     *   manifest:string,
     *   signature:string,
     *   sha256:string,
     *   version:string
     * }
     */
    public static function build(
        string $projectRoot,
        string $outputDir,
        string $version = '0.1.0-alpha.3',
        string $channel = ReleaseChannel::ALPHA,
        int $schemaVersion = 5,
        ?array $files = null,
    ): array {
        unset($projectRoot);
        if (!extension_loaded('sodium')) {
            throw new \RuntimeException('ext-sodium is required for update bundle tests.');
        }
        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0750, true);
        }

        $prefix = 'SecDesk-' . $version . '/';
        $files ??= [
            'app/Application.php' => "<?php\nnamespace SecDesk;\nfinal class Application {\n    public function __construct(string \$root) {}\n}\n",
            'public/index.php' => "<?php\nrequire dirname(__DIR__).'/vendor/autoload.php';\n",
            'composer.json' => "{\"name\":\"marchkov/secdesk\",\"require\":{\"php\":\"^8.4\"}}\n",
            'config/config.example.php' => "<?php\nreturn ['app'=>['version'=>'" . $version . "'],'update'=>['channel'=>'alpha','privileged_root'=>__DIR__.'/../var/secdesk-update']];\n",
            'CHANGELOG.md' => "# {$version}\n",
        ];
        $zipPath = $outputDir . '/SecDesk-' . $version . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Unable to create test package ZIP.');
        }
        $hashes = [];
        foreach ($files as $relative => $contents) {
            $zip->addFromString($prefix . $relative, $contents);
            $hashes[$relative] = hash('sha256', $contents);
        }
        if ($zip->close() !== true) {
            throw new \RuntimeException('Unable to finalize test package ZIP.');
        }
        $packageHash = hash_file('sha256', $zipPath);
        if (!is_string($packageHash)) {
            throw new \RuntimeException('Unable to hash test package.');
        }

        $keypair = \sodium_crypto_sign_keypair();
        $secret = \sodium_crypto_sign_secretkey($keypair);
        $public = \sodium_crypto_sign_publickey($keypair);
        $manifest = new ReleaseManifest(
            appId: ReleaseManifest::APP_ID,
            version: $version,
            channel: ReleaseChannel::normalize($channel),
            packageSha256: $packageHash,
            schemaVersion: $schemaVersion,
            files: $hashes,
            compatibility: ['min_php' => '8.4.0', 'extensions' => ['sodium', 'zip']],
            createdAt: gmdate('c'),
        );
        $canonical = $manifest->canonicalJson();
        $signature = \sodium_crypto_sign_detached($canonical, $secret);
        $manifestPath = $outputDir . '/manifest.json';
        $signaturePath = $outputDir . '/manifest.json.sig';
        file_put_contents($manifestPath, $canonical);
        file_put_contents($signaturePath, base64_encode($signature));

        return [
            'secret' => $secret,
            'public' => $public,
            'public_b64' => base64_encode($public),
            'zip' => $zipPath,
            'manifest' => $manifestPath,
            'signature' => $signaturePath,
            'sha256' => $packageHash,
            'version' => $version,
        ];
    }

    /**
     * Bundle whose Application constructor fails — used for post-install health rollback tests.
     *
     * @return array<string, string>
     */
    public static function healthFailureFiles(string $version): array
    {
        return [
            'app/Application.php' => "<?php\nnamespace SecDesk;\nfinal class Application {\n    public function __construct(string \$root) {\n        throw new \\RuntimeException('forced health failure');\n    }\n}\n",
            'public/index.php' => "<?php\nrequire dirname(__DIR__).'/vendor/autoload.php';\n",
            'composer.json' => "{\"name\":\"marchkov/secdesk\",\"require\":{\"php\":\"^8.4\"}}\n",
            'config/config.example.php' => "<?php\nreturn ['app'=>['version'=>'" . $version . "'],'update'=>['channel'=>'alpha','privileged_root'=>__DIR__.'/../var/secdesk-update','drain_seconds'=>1]];\n",
            'CHANGELOG.md' => "# {$version} health-fail fixture\n",
        ];
    }

    /**
     * Bundle that installs cleanly without replacing vendor (keeps host autoload).
     *
     * @return array<string, string>
     */
    public static function successfulMarkerFiles(string $version): array
    {
        return [
            'config/config.example.php' => "<?php\nreturn ['app'=>['version'=>'" . $version . "'],'update'=>['channel'=>'alpha','privileged_root'=>__DIR__.'/../var/secdesk-update','drain_seconds'=>1]];\n",
            'CHANGELOG.md' => "# {$version}\nmarker-ok\n",
            'docs/UPDATE_MARKER.txt' => "updated-to-{$version}\n",
            // Hidden file under resources/update/ (AlmaLinux UAT); must be removed on rollback.
            'resources/update/.uat-release-marker' => "uat-{$version}\n",
        ];
    }

    public static function writePublicKey(string $path, string $publicBinary): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        file_put_contents($path, base64_encode($publicBinary) . "\n");
    }
}
