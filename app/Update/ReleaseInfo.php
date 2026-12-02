<?php

declare(strict_types=1);

namespace SecDesk\Update;

/**
 * Metadata about an available release (online or offline).
 *
 * @phpstan-type AssetMap array{package?:string,manifest?:string,signature?:string,sha256?:string}
 */
final class ReleaseInfo
{
    /**
     * @param AssetMap $assets Absolute or resolvable URIs / paths for bundle parts
     */
    public function __construct(
        public readonly string $version,
        public readonly string $channel,
        public readonly string $notes,
        public readonly string $publishedAt,
        public readonly string $source,
        public readonly array $assets = [],
        public readonly ?string $tag = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'channel' => $this->channel,
            'notes' => $this->notes,
            'published_at' => $this->publishedAt,
            'source' => $this->source,
            'tag' => $this->tag,
            'assets' => $this->assets,
        ];
    }
}
