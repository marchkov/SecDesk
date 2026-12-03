<?php

declare(strict_types=1);

namespace SecDesk\Repositories;

use PDO;
use RuntimeException;
use SecDesk\Authorization\Role;
use SecDesk\Support\Clock;
use SecDesk\Support\Theme;

final class UserRepository
{
    public const USERNAME_MAX = 64;
    public const DISPLAY_NAME_MAX = 191;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Canonical username key for uniqueness and authentication on both engines.
     * Policy: trim + Unicode lowercase; diacritics are preserved (Novak ≠ Novák).
     * MariaDB stores this column with utf8mb4_bin so collation cannot collapse accents.
     */
    public static function normalizeUsername(string $username): string
    {
        return mb_strtolower(trim($username), 'UTF-8');
    }

    public static function assertValidUsername(string $username): string
    {
        $trimmed = trim($username);
        if ($trimmed === '' || mb_strlen($trimmed) > self::USERNAME_MAX) {
            throw new \InvalidArgumentException('Username length is invalid.');
        }
        if (preg_match('/^[\p{L}\p{N}._@+-]+$/u', $trimmed) !== 1) {
            throw new \InvalidArgumentException('Username contains invalid characters.');
        }
        return $trimmed;
    }

    public static function assertValidDisplayName(string $displayName): string
    {
        $trimmed = trim($displayName);
        if ($trimmed === '' || mb_strlen($trimmed) > self::DISPLAY_NAME_MAX) {
            throw new \InvalidArgumentException('Display name length is invalid.');
        }
        return $trimmed;
    }

    public static function isActiveFlag(mixed $value): bool
    {
        return (int) $value === 1;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUsername(string $username): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM users WHERE username_normalized = :username LIMIT 1'
        );
        $statement->execute(['username' => self::normalizeUsername($username)]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allOrdered(): array
    {
        $statement = $this->pdo->query(
            'SELECT id, username, display_name, role, is_active, preferred_theme, preferred_locale,
                    created_at, updated_at
             FROM users ORDER BY username_normalized ASC'
        );
        if ($statement === false) {
            return [];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();
        return $rows;
    }

    public function countActiveAdmins(): int
    {
        $statement = $this->pdo->query(
            "SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1"
        );
        if ($statement === false) {
            return 0;
        }
        return (int) $statement->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    public function create(
        string $username,
        string $displayName,
        string $passwordHash,
        string $role,
        bool $active = true
    ): array {
        $username = self::assertValidUsername($username);
        $displayName = self::assertValidDisplayName($displayName);
        if (!Role::isValid($role)) {
            throw new \InvalidArgumentException('Invalid role.');
        }

        $now = Clock::nowUtcString();
        $statement = $this->pdo->prepare(
            'INSERT INTO users (
                username, username_normalized, display_name, password_hash, role,
                is_active, preferred_theme, preferred_locale, password_changed_at, created_at, updated_at
             ) VALUES (
                :username, :username_normalized, :display_name, :password_hash, :role,
                :is_active, NULL, NULL, :password_changed_at, :created_at, :updated_at
             )'
        );
        $statement->execute([
            'username' => $username,
            'username_normalized' => self::normalizeUsername($username),
            'display_name' => $displayName,
            'password_hash' => $passwordHash,
            'role' => $role,
            'is_active' => $active ? 1 : 0,
            'password_changed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $user = $this->findById($id);
        if ($user === null) {
            throw new RuntimeException('Failed to load created user.');
        }
        return $user;
    }

    public function updateProfile(int $id, string $displayName, string $role, bool $active): void
    {
        $displayName = self::assertValidDisplayName($displayName);
        if (!Role::isValid($role)) {
            throw new \InvalidArgumentException('Invalid role.');
        }
        $statement = $this->pdo->prepare(
            'UPDATE users
             SET display_name = :display_name, role = :role, is_active = :is_active, updated_at = :updated_at
             WHERE id = :id'
        );
        $statement->execute([
            'display_name' => $displayName,
            'role' => $role,
            'is_active' => $active ? 1 : 0,
            'updated_at' => Clock::nowUtcString(),
            'id' => $id,
        ]);
    }

    /**
     * Atomically demote/deactivate while protecting the last active administrator.
     */
    public function updateProfileGuardingLastAdmin(
        int $id,
        string $displayName,
        string $role,
        bool $active
    ): void {
        $displayName = self::assertValidDisplayName($displayName);
        if (!Role::isValid($role)) {
            throw new \InvalidArgumentException('Invalid role.');
        }

        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $this->pdo->exec('BEGIN IMMEDIATE');
        } else {
            $this->pdo->beginTransaction();
        }

        try {
            if ($driver === 'mysql') {
                $lock = $this->pdo->query(
                    "SELECT id, role, is_active FROM users WHERE role = 'admin' AND is_active = 1 FOR UPDATE"
                );
                if ($lock === false) {
                    throw new RuntimeException('Unable to lock administrator rows.');
                }
                $lock->fetchAll();
            }

            $statement = $this->pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
            $statement->execute(['id' => $id]);
            $target = $statement->fetch();
            if (!is_array($target)) {
                throw new RuntimeException('User not found.');
            }

            $wasActiveAdmin = (string) $target['role'] === Role::ADMIN && self::isActiveFlag($target['is_active']);
            $demoting = $role !== Role::ADMIN || !$active;
            if ($wasActiveAdmin && $demoting) {
                $countStmt = $this->pdo->query(
                    "SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1"
                );
                $count = $countStmt !== false ? (int) $countStmt->fetchColumn() : 0;
                if ($count <= 1) {
                    throw new RuntimeException('Cannot demote or deactivate the last active administrator.');
                }
            }

            $update = $this->pdo->prepare(
                'UPDATE users
                 SET display_name = :display_name, role = :role, is_active = :is_active, updated_at = :updated_at
                 WHERE id = :id'
            );
            $update->execute([
                'display_name' => $displayName,
                'role' => $role,
                'is_active' => $active ? 1 : 0,
                'updated_at' => Clock::nowUtcString(),
                'id' => $id,
            ]);

            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function updatePassword(int $id, string $passwordHash): void
    {
        $now = Clock::nowUtcString();
        $statement = $this->pdo->prepare(
            'UPDATE users
             SET password_hash = :password_hash,
                 password_changed_at = :password_changed_at,
                 updated_at = :updated_at
             WHERE id = :id'
        );
        $statement->execute([
            'password_hash' => $passwordHash,
            'password_changed_at' => $now,
            'updated_at' => $now,
            'id' => $id,
        ]);
    }

    public function setPreferredTheme(int $id, string $theme): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE users
             SET preferred_theme = :preferred_theme, updated_at = :updated_at
             WHERE id = :id'
        );
        $statement->execute([
            'preferred_theme' => Theme::normalize($theme),
            'updated_at' => Clock::nowUtcString(),
            'id' => $id,
        ]);
    }

    public function setPreferredLocale(int $id, string $locale): void
    {
        if (!in_array($locale, ['cs', 'en'], true)) {
            throw new \InvalidArgumentException('Invalid locale.');
        }
        $statement = $this->pdo->prepare(
            'UPDATE users
             SET preferred_locale = :preferred_locale, updated_at = :updated_at
             WHERE id = :id'
        );
        $statement->execute([
            'preferred_locale' => $locale,
            'updated_at' => Clock::nowUtcString(),
            'id' => $id,
        ]);
    }

    public function setPreferredPageSize(int $id, int $size): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE users
             SET preferred_page_size = :preferred_page_size, updated_at = :updated_at
             WHERE id = :id'
        );
        $statement->execute([
            'preferred_page_size' => \SecDesk\Support\PageWindow::size($size),
            'updated_at' => Clock::nowUtcString(),
            'id' => $id,
        ]);
    }
}
