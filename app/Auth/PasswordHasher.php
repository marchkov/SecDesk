<?php

declare(strict_types=1);

namespace SecDesk\Auth;

use InvalidArgumentException;

final class PasswordHasher
{
    /**
     * Upper bound applied before hashing.
     * bcrypt (PASSWORD_DEFAULT fallback) silently truncates above 72 bytes;
     * Argon2id accepts longer input — keep a shared hard limit for both.
     */
    public const MAX_BYTES = 72;

    public function assertWithinLimits(string $password, int $minLength = 12): void
    {
        if (strlen($password) < $minLength) {
            throw new InvalidArgumentException('Password must be at least ' . $minLength . ' characters.');
        }
        if (strlen($password) > self::MAX_BYTES) {
            throw new InvalidArgumentException(
                'Password must be at most ' . self::MAX_BYTES . ' bytes for the configured hash algorithm.'
            );
        }
    }

    public function hash(string $password): string
    {
        $this->assertWithinLimits($password);
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        return password_hash($password, $algo);
    }

    public function verify(string $password, string $hash): bool
    {
        if (strlen($password) > self::MAX_BYTES) {
            return false;
        }
        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        return password_needs_rehash($hash, $algo);
    }
}
