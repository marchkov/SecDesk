<?php

declare(strict_types=1);

namespace SecDesk\Support;

final class PageWindow
{
    /** @var list<int> */
    public const SIZES = [25, 50, 100, 200];

    public const DEFAULT_SIZE = 50;

    public static function size(mixed $value): int
    {
        $size = is_numeric($value) ? (int) $value : self::DEFAULT_SIZE;

        return in_array($size, self::SIZES, true) ? $size : self::DEFAULT_SIZE;
    }

    public static function number(mixed $value): int
    {
        $page = is_numeric($value) ? (int) $value : 1;

        return max(1, min(10000, $page));
    }

    /**
     * @return array{page:int,pages:int,per_page:int,total:int,offset:int,from:int,to:int}
     */
    public static function slice(int $total, int $page, int $perPage): array
    {
        $total = max(0, $total);
        $perPage = self::size($perPage);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(self::number($page), $pages);
        $offset = ($page - 1) * $perPage;
        $from = $total === 0 ? 0 : $offset + 1;
        $to = min($offset + $perPage, $total);

        return [
            'page' => $page,
            'pages' => $pages,
            'per_page' => $perPage,
            'total' => $total,
            'offset' => $offset,
            'from' => $from,
            'to' => $to,
        ];
    }
}
