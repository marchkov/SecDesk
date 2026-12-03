<?php

declare(strict_types=1);

namespace SecDesk\Services\Import;

use RuntimeException;

final class ImportException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?int $relatedId = null,
    ) {
        parent::__construct($message);
    }
}
