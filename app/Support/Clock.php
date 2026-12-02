<?php

declare(strict_types=1);

namespace SecDesk\Support;

final class Clock
{
    public static function nowUtc(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function nowUtcString(): string
    {
        return self::nowUtc()->format('Y-m-d H:i:s');
    }
}
