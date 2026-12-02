<?php

declare(strict_types=1);

namespace SecDesk\Authorization;

final class Role
{
    public const ADMIN = 'admin';
    public const TECHNICIAN = 'technician';
    public const VIEWER = 'viewer';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::ADMIN, self::TECHNICIAN, self::VIEWER];
    }

    public static function isValid(string $role): bool
    {
        return in_array($role, self::all(), true);
    }
}
