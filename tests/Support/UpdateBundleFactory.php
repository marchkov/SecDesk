<?php

declare(strict_types=1);

namespace SecDesk\Tests\Support;

use SecDesk\Update\ReleaseBundleBuilder;
use SecDesk\Update\ReleaseChannel;

/**
 * Builds ephemeral signed bundles for updater tests.
 */
final class UpdateBundleFactory
{
    /**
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
    ): array {
        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0750, true);
        }
        if (!extension_loaded('sodium')) {
            throw new \RuntimeException('ext-sodium is required for update bundle tests.');
        }
        $keypair = \sodium_crypto_sign_keypair();
        $secret = \sodium_crypto_sign_secretkey($keypair);
        $public = \sodium_crypto_sign_publickey($keypair);
        $built = (new ReleaseBundleBuilder())->buildSigned(
            $projectRoot,
            $version,
            $channel,
            $outputDir,
            $secret
        );
        return [
            'secret' => $secret,
            'public' => $public,
            'public_b64' => base64_encode($public),
            'zip' => $built['zip'],
            'manifest' => $built['manifest'],
            'signature' => $built['signature'],
            'sha256' => $built['sha256'],
            'version' => $version,
        ];
    }

    public static function writePublicKey(string $path, string $publicBinary): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        file_put_contents($path, base64_encode($publicBinary));
    }
}
