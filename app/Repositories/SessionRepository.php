<?php

declare(strict_types=1);

namespace SecDesk\Repositories;

use PDO;
use SecDesk\Support\Clock;

final class SessionRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function hashSessionId(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    public function create(
        int $userId,
        string $sessionId,
        string $ip,
        string $userAgent,
        string $absoluteExpiresAt
    ): void {
        $now = Clock::nowUtcString();
        $statement = $this->pdo->prepare(
            'INSERT INTO user_sessions (
                user_id, session_id, ip_address, user_agent,
                created_at, last_seen_at, absolute_expires_at, revoked_at
             ) VALUES (
                :user_id, :session_id, :ip_address, :user_agent,
                :created_at, :last_seen_at, :absolute_expires_at, NULL
             )'
        );
        $statement->execute([
            'user_id' => $userId,
            'session_id' => self::hashSessionId($sessionId),
            'ip_address' => $ip,
            'user_agent' => $userAgent,
            'created_at' => $now,
            'last_seen_at' => $now,
            'absolute_expires_at' => $absoluteExpiresAt,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActive(string $sessionId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM user_sessions
             WHERE session_id = :session_id AND revoked_at IS NULL
             LIMIT 1'
        );
        $statement->execute(['session_id' => self::hashSessionId($sessionId)]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    public function touch(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE user_sessions SET last_seen_at = :last_seen_at
             WHERE session_id = :session_id AND revoked_at IS NULL'
        );
        $statement->execute([
            'last_seen_at' => Clock::nowUtcString(),
            'session_id' => self::hashSessionId($sessionId),
        ]);
    }

    public function revoke(string $sessionId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE user_sessions SET revoked_at = :revoked_at
             WHERE session_id = :session_id AND revoked_at IS NULL'
        );
        $statement->execute([
            'revoked_at' => Clock::nowUtcString(),
            'session_id' => self::hashSessionId($sessionId),
        ]);
    }

    public function revokeAllForUser(int $userId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE user_sessions SET revoked_at = :revoked_at
             WHERE user_id = :user_id AND revoked_at IS NULL'
        );
        $statement->execute([
            'revoked_at' => Clock::nowUtcString(),
            'user_id' => $userId,
        ]);
    }
}
