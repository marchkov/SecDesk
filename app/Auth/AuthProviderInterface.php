<?php

declare(strict_types=1);

namespace SecDesk\Auth;

/**
 * Authentication provider contract.
 * Local DB is implemented now; LDAP/AD and OIDC can plug in later.
 */
interface AuthProviderInterface
{
    public function getName(): string;

    /**
     * @return array<string, mixed>|null User row on success
     */
    public function authenticate(string $username, string $password): ?array;
}
