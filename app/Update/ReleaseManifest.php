<?php

declare(strict_types=1);

namespace SecDesk\Update;

/**
 * Signed release manifest (payload only — signature travels separately).
 */
final class ReleaseManifest
{
    public const APP_ID = 'secdesk';
    public const FORMAT_VERSION = 1;

    /**
     * @param array<string, string> $files Relative posix path => sha256 hex
     * @param array<string, mixed> $compatibility
     */
    public function __construct(
        public readonly string $appId,
        public readonly string $version,
        public readonly string $channel,
        public readonly string $packageSha256,
        public readonly int $schemaVersion,
        public readonly array $files,
        public readonly array $compatibility = [],
        public readonly int $formatVersion = self::FORMAT_VERSION,
        public readonly string $createdAt = '',
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $files = [];
        $rawFiles = $data['files'] ?? [];
        if (is_array($rawFiles)) {
            foreach ($rawFiles as $path => $hash) {
                if (is_string($path) && is_string($hash) && $path !== '' && $hash !== '') {
                    $files[$path] = strtolower($hash);
                }
            }
        }

        $compatibility = is_array($data['compatibility'] ?? null) ? $data['compatibility'] : [];

        return new self(
            appId: (string) ($data['app_id'] ?? ''),
            version: (string) ($data['version'] ?? ''),
            channel: ReleaseChannel::normalize((string) ($data['channel'] ?? 'stable')),
            packageSha256: strtolower((string) ($data['package_sha256'] ?? '')),
            schemaVersion: (int) ($data['schema_version'] ?? 0),
            files: $files,
            compatibility: $compatibility,
            formatVersion: (int) ($data['format_version'] ?? self::FORMAT_VERSION),
            createdAt: (string) ($data['created_at'] ?? ''),
        );
    }

    /**
     * Canonical JSON used for Ed25519 signatures (sorted keys, unescaped unicode/slashes).
     */
    public function canonicalJson(): string
    {
        $payload = $this->toArray();
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new \RuntimeException('Unable to encode release manifest.');
        }
        return $json;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $files = $this->files;
        ksort($files);
        $compatibility = $this->compatibility;
        ksort($compatibility);

        return [
            'format_version' => $this->formatVersion,
            'app_id' => $this->appId,
            'version' => $this->version,
            'channel' => $this->channel,
            'package_sha256' => $this->packageSha256,
            'schema_version' => $this->schemaVersion,
            'compatibility' => $compatibility,
            'created_at' => $this->createdAt,
            'files' => $files,
        ];
    }
}
