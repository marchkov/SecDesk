<?php

declare(strict_types=1);

namespace SecDesk\Services\Import;

/**
 * Keeps CSV uploads and reports the other files the operator did not have to remove.
 */
final class UploadSelection
{
    /**
     * @param list<array{tmp_name:string,name:string,error:int,size:int}> $uploads
     * @return array{
     *   accepted:list<array{tmp_name:string,name:string,error:int,size:int}>,
     *   skipped:list<array{name:string,extension:string}>
     * }
     */
    public static function partition(array $uploads): array
    {
        $accepted = [];
        $skipped = [];
        foreach ($uploads as $upload) {
            $name = self::baseName((string) ($upload['name'] ?? ''));
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($extension !== 'csv') {
                $skipped[] = ['name' => $name, 'extension' => $extension === '' ? 'unknown' : $extension];
                continue;
            }
            $upload['name'] = $name;
            $accepted[] = $upload;
        }

        return ['accepted' => $accepted, 'skipped' => $skipped];
    }

    public static function baseName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $base = basename($name);

        return $base === '' || $base === '.' || $base === '/' ? 'upload.csv' : $base;
    }
}
