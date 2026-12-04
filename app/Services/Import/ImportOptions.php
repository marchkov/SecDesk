<?php

declare(strict_types=1);

namespace SecDesk\Services\Import;

/**
 * Operator choices revalidated on accept. They are not taken from the session.
 */
final class ImportOptions
{
    /**
     * @param array<string, array{action:string,asset_id:?int}> $resolutions
     */
    public function __construct(
        public readonly string $networkFallback,
        public readonly ?string $scanName,
        public readonly ?string $confirmedStartedAt,
        public readonly bool $confirmMissingTime,
        public readonly array $resolutions,
    ) {
    }
}
