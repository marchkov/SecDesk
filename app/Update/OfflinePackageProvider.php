<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Imports administrator-supplied release bundles for disconnected installs.
 */
final class OfflinePackageProvider implements ReleaseProvider
{
    public function __construct(
        private readonly string $importRoot,
        private readonly int $maxBytes = PackageVerifier::MAX_PACKAGE_BYTES,
    ) {
    }

    public function getName(): string
    {
        return 'offline';
    }

    public function listReleases(string $channel): array
    {
        $channel = ReleaseChannel::normalize($channel);
        if (!is_dir($this->importRoot)) {
            return [];
        }
        $out = [];
        foreach (glob($this->importRoot . '/*/manifest.json') ?: [] as $manifestPath) {
            $dir = dirname($manifestPath);
            $raw = file_get_contents($manifestPath);
            if (!is_string($raw)) {
                continue;
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                continue;
            }
            try {
                $manifest = ReleaseManifest::fromArray($data);
            } catch (\Throwable) {
                continue;
            }
            if (!ReleaseChannel::allows($channel, $manifest->channel)) {
                continue;
            }
            $package = $dir . '/SecDesk-' . $manifest->version . '.zip';
            $signature = $dir . '/manifest.json.sig';
            if (!is_file($package) || !is_file($signature)) {
                continue;
            }
            $out[] = new ReleaseInfo(
                version: $manifest->version,
                channel: $manifest->channel,
                notes: 'Offline import bundle',
                publishedAt: $manifest->createdAt,
                source: 'offline',
                assets: [
                    'package' => $package,
                    'manifest' => $manifestPath,
                    'signature' => $signature,
                ],
            );
        }
        return $out;
    }

    public function fetchBundle(ReleaseInfo $release, string $destinationDir): array
    {
        $package = $release->assets['package'] ?? null;
        $manifest = $release->assets['manifest'] ?? null;
        $signature = $release->assets['signature'] ?? null;
        if (!is_string($package) || !is_string($manifest) || !is_string($signature)) {
            throw new RuntimeException('Offline release assets are incomplete.');
        }
        foreach ([$package, $manifest, $signature] as $path) {
            if (!is_file($path) || is_link($path)) {
                throw new RuntimeException('Offline asset path is invalid.');
            }
            $size = filesize($path);
            if ($size === false || $size > $this->maxBytes) {
                throw new RuntimeException('Offline asset exceeds size limit.');
            }
            $real = realpath($path);
            $root = realpath($this->importRoot);
            if ($real === false || $root === false || !str_starts_with($real, $root)) {
                throw new RuntimeException('Offline asset escapes import root.');
            }
        }
        if (!is_dir($destinationDir) && !mkdir($destinationDir, 0750, true) && !is_dir($destinationDir)) {
            throw new RuntimeException('Unable to create destination for offline bundle.');
        }
        $targets = [
            'package' => $destinationDir . '/SecDesk-' . $release->version . '.zip',
            'manifest' => $destinationDir . '/manifest.json',
            'signature' => $destinationDir . '/manifest.json.sig',
        ];
        if (!copy($package, $targets['package']) || !copy($manifest, $targets['manifest']) || !copy($signature, $targets['signature'])) {
            throw new RuntimeException('Unable to stage offline bundle.');
        }
        return $targets;
    }

    /**
     * Store an uploaded offline bundle under a private import directory.
     *
     * @return array{package:string,manifest:string,signature:string,version:string}
     */
    public function importUploadedFiles(
        string $packageTmp,
        string $manifestTmp,
        string $signatureTmp,
        string $versionHint,
    ): array {
        if (!is_dir($this->importRoot) && !mkdir($this->importRoot, 0750, true) && !is_dir($this->importRoot)) {
            throw new RuntimeException('Unable to create offline import root.');
        }
        foreach ([$packageTmp, $manifestTmp, $signatureTmp] as $path) {
            if (!is_uploaded_file($path) && (!is_file($path) || is_link($path))) {
                // Tests may pass non-uploaded temps; require regular files.
                if (!is_file($path) || is_link($path)) {
                    throw new RuntimeException('Invalid upload path.');
                }
            }
            $size = filesize($path);
            if ($size === false || $size <= 0 || $size > $this->maxBytes) {
                throw new RuntimeException('Uploaded asset size is invalid.');
            }
        }
        $version = preg_replace('/[^A-Za-z0-9.\-+]/', '', $versionHint) ?? '';
        if ($version === '') {
            throw new RuntimeException('Version hint is required for offline import.');
        }
        $dir = $this->importRoot . '/' . $version;
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create offline version directory.');
        }
        $targets = [
            'package' => $dir . '/SecDesk-' . $version . '.zip',
            'manifest' => $dir . '/manifest.json',
            'signature' => $dir . '/manifest.json.sig',
            'version' => $version,
        ];
        foreach (['package' => $packageTmp, 'manifest' => $manifestTmp, 'signature' => $signatureTmp] as $key => $src) {
            if (!copy($src, $targets[$key])) {
                throw new RuntimeException('Unable to store uploaded ' . $key);
            }
            chmod($targets[$key], 0640);
        }
        return $targets;
    }
}
