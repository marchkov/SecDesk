<?php

declare(strict_types=1);

namespace SecDesk\Auth;

use SecDesk\Repositories\UserRepository;

final class LocalAuthProvider implements AuthProviderInterface
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordHasher $hasher,
    ) {
    }

    public function getName(): string
    {
        return 'local';
    }

    public function authenticate(string $username, string $password): ?array
    {
        $user = $this->users->findByUsername($username);
        if ($user === null) {
            return null;
        }
        if (!(bool) $user['is_active']) {
            return null;
        }
        if (!$this->hasher->verify($password, (string) $user['password_hash'])) {
            return null;
        }
        if ($this->hasher->needsRehash((string) $user['password_hash'])) {
            $this->users->updatePassword((int) $user['id'], $this->hasher->hash($password));
            $user = $this->users->findById((int) $user['id']) ?? $user;
        }
        return $user;
    }
}
