<?php

declare(strict_types=1);

namespace SecDesk\Repositories;

use PDO;
use SecDesk\Support\Clock;

final class UserRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function normalizeUsername(string $username): string
    {
        return mb_strtolower(trim($username), 'UTF-8');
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
            'SELECT id, username, display_name, role, is_active, created_at, updated_at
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
        $now = Clock::nowUtcString();
        $statement = $this->pdo->prepare(
            'INSERT INTO users (
                username, username_normalized, display_name, password_hash, role,
                is_active, password_changed_at, created_at, updated_at
             ) VALUES (
                :username, :username_normalized, :display_name, :password_hash, :role,
                :is_active, :password_changed_at, :created_at, :updated_at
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
            throw new \RuntimeException('Failed to load created user.');
        }
        return $user;
    }

    public function updateProfile(int $id, string $displayName, string $role, bool $active): void
    {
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
}
