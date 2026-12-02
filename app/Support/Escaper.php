<?php

declare(strict_types=1);

namespace SecDesk\Support;

final class Escaper
{
    public static function html(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function attr(?string $value): string
    {
        return self::html($value);
    }
}
