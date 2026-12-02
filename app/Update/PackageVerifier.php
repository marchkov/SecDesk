<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;
use ZipArchive;

/**
 * Verifies SHA-256 + Ed25519 signatures and safe ZIP extraction constraints.
 * The trusted public key is never taken from the package itself.
 */
final class PackageVerifier
{
    public const MAX_PACKAGE_BYTES = 104857600; // 100 MiB
    public const MAX_EXTRACTED_BYTES = 524288000; // 500 MiB
    public const MAX_FILES = 20000;

    public function __construct(
        private readonly string $publicKeyBinary,
        private readonly VersionComparator $versions = new VersionComparator(),
    ) {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new RuntimeException('ext-sodium is required for release verification.');
        }
        if (strlen($this->publicKeyBinary) !== \SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException('Invalid Ed25519 public key length.');
        }
    }

    public static function loadPublicKeyFromFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Release public key file is missing or unreadable.');
        }
        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            throw new RuntimeException('Release public key file is empty.');
        }
        $raw = trim($raw);
        if (str_contains($raw, 'BEGIN')) {
            if (!preg_match('/-----BEGIN[^-]+-----(.*)-----END[^-]+-----/s', $raw, $m)) {
                throw new RuntimeException('Unable to parse PEM public key.');
            }
            $raw = preg_replace('/\s+/', '', $m[1]) ?? '';
        }
        $decoded = base64_decode($raw, true);
        if ($decoded === false) {
            throw new RuntimeException('Public key must be raw binary or base64/PEM.');
        }
        return new self($decoded);
    }

    /**
     * @return array{manifest:ReleaseManifest,package_sha256:string}
     */
    public function verifyBundle(
        string $packagePath,
        string $manifestPath,
        string $signaturePath,
        string $installedVersion,
        string $configuredChannel,
        bool $allowDowngrade = false,
    ): array {
        $this->assertReadableFile($packagePath, 'package');
        $this->assertReadableFile($manifestPath, 'manifest');
        $this->assertReadableFile($signaturePath, 'signature');

        $packageSize = filesize($packagePath);
        if ($packageSize === false || $packageSize <= 0 || $packageSize > self::MAX_PACKAGE_BYTES) {
            throw new RuntimeException('Package size is missing, empty, or exceeds the configured limit.');
        }

        $manifestJson = file_get_contents($manifestPath);
        if (!is_string($manifestJson) || $manifestJson === '') {
            throw new RuntimeException('Manifest is empty.');
        }
        $signature = $this->readSignature($signaturePath);
        if ($signature === '' || !\sodium_crypto_sign_verify_detached($signature, $manifestJson, $this->publicKeyBinary)) {
            throw new RuntimeException('Manifest Ed25519 signature verification failed.');
        }

        $decoded = json_decode($manifestJson, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Manifest JSON is invalid.');
        }
        $manifest = ReleaseManifest::fromArray($decoded);
        if ($manifest->appId !== ReleaseManifest::APP_ID) {
            throw new RuntimeException('Manifest application identifier is not secdesk.');
        }
        if ($manifest->formatVersion !== ReleaseManifest::FORMAT_VERSION) {
            throw new RuntimeException('Unsupported manifest format version.');
        }
        // Signature already covered the exact manifest bytes; decoded fields are enforced below.

        if (!ReleaseChannel::allows($configuredChannel, $manifest->channel)) {
            throw new RuntimeException('Release channel is not permitted by configuration.');
        }

        try {
            $cmp = $this->versions->compare($manifest->version, $installedVersion);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('Unsupported release version: ' . $e->getMessage(), 0, $e);
        }
        if ($cmp === 0) {
            throw new RuntimeException('Release version matches the installed version.');
        }
        if ($cmp < 0 && !$allowDowngrade) {
            throw new RuntimeException('Unauthorized downgrade refused.');
        }

        $packageHash = hash_file('sha256', $packagePath);
        if (!is_string($packageHash) || !hash_equals($manifest->packageSha256, $packageHash)) {
            throw new RuntimeException('Package SHA-256 does not match the signed manifest.');
        }

        $this->assertZipSafety($packagePath, $manifest);

        return [
            'manifest' => $manifest,
            'package_sha256' => $packageHash,
        ];
    }

    /**
     * Extract verified package into $targetDir (must be empty private staging).
     */
    public function extractVerified(string $packagePath, ReleaseManifest $manifest, string $targetDir): void
    {
        if (!is_dir($targetDir) && !mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Unable to create extraction directory.');
        }
        $zip = new ZipArchive();
        if ($zip->open($packagePath) !== true) {
            throw new RuntimeException('Unable to open package ZIP.');
        }
        try {
            $prefix = 'SecDesk-' . $manifest->version . '/';
            $written = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name) || $name === '') {
                    throw new RuntimeException('ZIP entry name is invalid.');
                }
                $this->assertSafeZipName($name);
                if (str_ends_with($name, '/')) {
                    continue;
                }
                if (!str_starts_with($name, $prefix)) {
                    throw new RuntimeException('ZIP entry is outside the expected package prefix.');
                }
                $relative = substr($name, strlen($prefix));
                if ($relative === '') {
                    continue;
                }
                $stat = $zip->statIndex($i);
                $size = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
                $written += $size;
                if ($written > self::MAX_EXTRACTED_BYTES) {
                    throw new RuntimeException('Extracted package exceeds size limit.');
                }
                $dest = $targetDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $destDir = dirname($dest);
                if (!is_dir($destDir) && !mkdir($destDir, 0750, true) && !is_dir($destDir)) {
                    throw new RuntimeException('Unable to create destination directory for ZIP entry.');
                }
                $stream = $zip->getStream($name);
                if ($stream === false) {
                    throw new RuntimeException('Unable to read ZIP entry stream.');
                }
                $out = fopen($dest, 'wb');
                if ($out === false) {
                    fclose($stream);
                    throw new RuntimeException('Unable to write extracted file.');
                }
                stream_copy_to_stream($stream, $out);
                fclose($stream);
                fclose($out);
                if (isset($manifest->files[$relative])) {
                    $hash = hash_file('sha256', $dest);
                    if (!is_string($hash) || !hash_equals($manifest->files[$relative], $hash)) {
                        throw new RuntimeException('Extracted file hash mismatch: ' . $relative);
                    }
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function assertZipSafety(string $packagePath, ReleaseManifest $manifest): void
    {
        $zip = new ZipArchive();
        if ($zip->open($packagePath) !== true) {
            throw new RuntimeException('Unable to open package ZIP for inspection.');
        }
        try {
            if ($zip->numFiles > self::MAX_FILES) {
                throw new RuntimeException('Package contains too many entries.');
            }
            $seen = [];
            $total = 0;
            $prefix = 'SecDesk-' . $manifest->version . '/';
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name)) {
                    throw new RuntimeException('ZIP entry name missing.');
                }
                $this->assertSafeZipName($name);
                $normalized = strtolower(rtrim(str_replace('\\', '/', $name), '/'));
                if (isset($seen[$normalized])) {
                    throw new RuntimeException('Duplicate or conflicting ZIP entries detected.');
                }
                $seen[$normalized] = true;
                if (!str_ends_with($name, '/') && !str_starts_with($name, $prefix)) {
                    throw new RuntimeException('ZIP entry escapes package prefix.');
                }
                $stat = $zip->statIndex($i);
                if (is_array($stat)) {
                    $total += (int) ($stat['size'] ?? 0);
                }
                if ($total > self::MAX_EXTRACTED_BYTES) {
                    throw new RuntimeException('Package uncompressed size exceeds limit.');
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function assertSafeZipName(string $name): void
    {
        $posix = str_replace('\\', '/', $name);
        if ($posix === '' || str_starts_with($posix, '/') || preg_match('#^[A-Za-z]:/#', $posix) === 1) {
            throw new RuntimeException('ZIP entry uses an absolute path.');
        }
        if (str_contains($posix, "\0")) {
            throw new RuntimeException('ZIP entry contains a NUL byte.');
        }
        foreach (explode('/', $posix) as $part) {
            if ($part === '..') {
                throw new RuntimeException('ZIP path traversal rejected.');
            }
        }
        // ZipArchive may expose link types via getExternalAttributesIndex — reject symlink bit when present.
    }

    private function readSignature(string $path): string
    {
        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            throw new RuntimeException('Signature file is empty.');
        }
        $raw = trim($raw);
        if (strlen($raw) === \SODIUM_CRYPTO_SIGN_BYTES) {
            return $raw;
        }
        $decoded = base64_decode($raw, true);
        if ($decoded !== false && strlen($decoded) === \SODIUM_CRYPTO_SIGN_BYTES) {
            return $decoded;
        }
        throw new RuntimeException('Signature must be 64 raw bytes or base64.');
    }

    private function assertReadableFile(string $path, string $label): void
    {
        if (!is_file($path) || !is_readable($path) || is_link($path)) {
            throw new RuntimeException('Invalid or unsafe ' . $label . ' path.');
        }
        $real = realpath($path);
        if ($real === false) {
            throw new RuntimeException('Unable to resolve ' . $label . ' path.');
        }
    }
}
