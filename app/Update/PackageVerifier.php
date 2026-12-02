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
        if (!is_file($path) || !is_readable($path) || is_link($path)) {
            throw new RuntimeException('Release public key file is missing or unreadable.');
        }
        PathGuard::assertNoSymlinkAncestors($path);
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
        PathGuard::assertNoSymlinkAncestors($packagePath);
        PathGuard::assertNoSymlinkAncestors($manifestPath);
        PathGuard::assertNoSymlinkAncestors($signaturePath);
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
        $this->assertStrictManifestShape($decoded);
        $manifest = ReleaseManifest::fromArray($decoded);
        if ($manifest->appId !== ReleaseManifest::APP_ID) {
            throw new RuntimeException('Manifest application identifier is not secdesk.');
        }
        if ($manifest->formatVersion !== ReleaseManifest::FORMAT_VERSION) {
            throw new RuntimeException('Unsupported manifest format version.');
        }
        if ($manifest->files === []) {
            throw new RuntimeException('Signed manifest inventory must not be empty.');
        }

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

        $this->assertCompatibility($manifest);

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
     * Extract verified package into $targetDir using the exact same package bytes already verified.
     */
    public function extractVerified(string $packagePath, ReleaseManifest $manifest, string $targetDir): void
    {
        PathGuard::assertSafeDirectory($targetDir, true, 0750);
        PathGuard::assertNoSymlinkAncestors($packagePath);
        if (is_link($packagePath) || !is_file($packagePath)) {
            throw new RuntimeException('Package path is unsafe for extraction.');
        }
        $hash = hash_file('sha256', $packagePath);
        if (!is_string($hash) || !hash_equals($manifest->packageSha256, $hash)) {
            throw new RuntimeException('Package bytes changed after verification (TOCTOU).');
        }

        $zip = new ZipArchive();
        if ($zip->open($packagePath) !== true) {
            throw new RuntimeException('Unable to open package ZIP.');
        }
        $extracted = [];
        try {
            $prefix = 'SecDesk-' . $manifest->version . '/';
            $written = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name) || $name === '') {
                    throw new RuntimeException('ZIP entry name is invalid.');
                }
                $this->assertSafeZipName($name);
                $this->assertNotSymlinkEntry($zip, $i, $name);
                if (str_ends_with($name, '/')) {
                    continue;
                }
                if (!str_starts_with($name, $prefix)) {
                    throw new RuntimeException('ZIP entry is outside the expected package prefix.');
                }
                $relative = substr($name, strlen($prefix));
                if ($relative === '' || !isset($manifest->files[$relative])) {
                    throw new RuntimeException('ZIP entry missing from signed inventory: ' . $relative);
                }
                $stat = $zip->statIndex($i);
                $size = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
                $written += $size;
                if ($written > self::MAX_EXTRACTED_BYTES) {
                    throw new RuntimeException('Extracted package exceeds size limit.');
                }
                $dest = $targetDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $destDir = dirname($dest);
                PathGuard::assertSafeDirectory($destDir, true, 0750);
                $stream = $zip->getStream($name);
                if ($stream === false) {
                    throw new RuntimeException('Unable to read ZIP entry stream.');
                }
                $tmp = $dest . '.partial-' . bin2hex(random_bytes(4));
                $out = fopen($tmp, 'wb');
                if ($out === false) {
                    fclose($stream);
                    throw new RuntimeException('Unable to write extracted file.');
                }
                stream_copy_to_stream($stream, $out);
                fclose($stream);
                fclose($out);
                if (!rename($tmp, $dest)) {
                    @unlink($tmp);
                    throw new RuntimeException('Unable to finalize extracted file.');
                }
                $fileHash = hash_file('sha256', $dest);
                if (!is_string($fileHash) || !hash_equals($manifest->files[$relative], $fileHash)) {
                    throw new RuntimeException('Extracted file hash mismatch: ' . $relative);
                }
                $extracted[$relative] = true;
            }
        } finally {
            $zip->close();
        }
        foreach ($manifest->files as $relative => $_hash) {
            if (!isset($extracted[$relative])) {
                throw new RuntimeException('Signed inventory file missing from archive: ' . $relative);
            }
        }
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function assertStrictManifestShape(array $decoded): void
    {
        foreach (['format_version', 'app_id', 'version', 'channel', 'package_sha256', 'schema_version', 'files'] as $key) {
            if (!array_key_exists($key, $decoded)) {
                throw new RuntimeException('Manifest missing required field: ' . $key);
            }
        }
        if (!is_array($decoded['files'])) {
            throw new RuntimeException('Manifest files inventory must be an object.');
        }
        foreach ($decoded['files'] as $path => $hash) {
            if (!is_string($path) || $path === '' || str_contains($path, '..') || str_starts_with($path, '/')) {
                throw new RuntimeException('Manifest inventory path is unsafe.');
            }
            if (!is_string($hash) || preg_match('/^[a-f0-9]{64}$/', strtolower($hash)) !== 1) {
                throw new RuntimeException('Manifest inventory hash is invalid.');
            }
        }
    }

    private function assertCompatibility(ReleaseManifest $manifest): void
    {
        $compat = $manifest->compatibility;
        $minPhp = isset($compat['min_php']) && is_string($compat['min_php']) ? $compat['min_php'] : null;
        if ($minPhp !== null && version_compare(PHP_VERSION, $minPhp, '<')) {
            throw new RuntimeException('Host PHP version does not satisfy signed compatibility.min_php.');
        }
        $extensions = $compat['extensions'] ?? null;
        if (is_array($extensions)) {
            foreach ($extensions as $ext) {
                if (is_string($ext) && $ext !== '' && !extension_loaded($ext)) {
                    throw new RuntimeException('Missing required extension from signed compatibility: ' . $ext);
                }
            }
        }
        $maxSchema = $compat['max_schema_version'] ?? null;
        if (is_int($maxSchema) && $manifest->schemaVersion > $maxSchema) {
            throw new RuntimeException('Manifest schema_version exceeds compatibility.max_schema_version.');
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
            $archiveFiles = [];
            $total = 0;
            $prefix = 'SecDesk-' . $manifest->version . '/';
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name)) {
                    throw new RuntimeException('ZIP entry name missing.');
                }
                $this->assertSafeZipName($name);
                $this->assertNotSymlinkEntry($zip, $i, $name);
                $normalized = strtolower(rtrim(str_replace('\\', '/', $name), '/'));
                // Alias collision: foo/bar and foo//bar / Foo/Bar
                $alias = preg_replace('#/+#', '/', $normalized) ?? $normalized;
                if (isset($seen[$alias])) {
                    throw new RuntimeException('Duplicate or conflicting ZIP entries detected.');
                }
                $seen[$alias] = true;
                if (str_ends_with($name, '/')) {
                    continue;
                }
                if (!str_starts_with($name, $prefix)) {
                    throw new RuntimeException('ZIP entry escapes package prefix.');
                }
                $relative = substr($name, strlen($prefix));
                $archiveFiles[$relative] = true;
                $stat = $zip->statIndex($i);
                if (is_array($stat)) {
                    $total += (int) ($stat['size'] ?? 0);
                }
                if ($total > self::MAX_EXTRACTED_BYTES) {
                    throw new RuntimeException('Package uncompressed size exceeds limit.');
                }
            }
            ksort($archiveFiles);
            $inventory = $manifest->files;
            ksort($inventory);
            if (array_keys($archiveFiles) !== array_keys($inventory)) {
                throw new RuntimeException('Archive file set does not exactly match signed inventory.');
            }
        } finally {
            $zip->close();
        }
    }

    private function assertNotSymlinkEntry(ZipArchive $zip, int $index, string $name): void
    {
        // Unix symlink: external attributes mode type 0120000 in high 16 bits.
        $opsys = 0;
        $attr = 0;
        if ($zip->getExternalAttributesIndex($index, $opsys, $attr)) {
            if ($opsys === ZipArchive::OPSYS_UNIX) {
                $mode = ($attr >> 16) & 0xFFFF;
                if (($mode & 0xF000) === 0xA000) {
                    throw new RuntimeException('ZIP symbolic link rejected: ' . $name);
                }
            }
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
        if (realpath($path) === false) {
            throw new RuntimeException('Unable to resolve ' . $label . ' path.');
        }
    }
}
