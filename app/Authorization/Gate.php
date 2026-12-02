<?php

declare(strict_types=1);

namespace SecDesk\Authorization;

use SecDesk\Repositories\UserRepository;

final class Gate
{
    /**
     * @param array<string, mixed>|null $user
     */
    public function allows(?array $user, string $permission): bool
    {
        if ($user === null) {
            return false;
        }
        if (!UserRepository::isActiveFlag($user['is_active'] ?? 0)) {
            return false;
        }
        $role = (string) ($user['role'] ?? '');
        $map = Permission::map();
        if (!isset($map[$role])) {
            return false;
        }
        return in_array($permission, $map[$role], true);
    }

    /**
     * @param array<string, mixed>|null $user
     */
    public function denyUnless(?array $user, string $permission): void
    {
        if (!$this->allows($user, $permission)) {
            throw new AuthorizationException('Forbidden.');
        }
    }
}
