<?php

declare(strict_types=1);

namespace SecDesk\Repositories;

use PDO;
use SecDesk\Support\Clock;

final class LoginAttemptRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function record(?string $usernameNormalized, string $ip, bool $succeeded): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO login_attempts (username_normalized, ip_address, succeeded, created_at)
             VALUES (:username_normalized, :ip_address, :succeeded, :created_at)'
        );
        $statement->execute([
            'username_normalized' => $usernameNormalized,
            'ip_address' => $ip,
            'succeeded' => $succeeded ? 1 : 0,
            'created_at' => Clock::nowUtcString(),
        ]);
    }

    public function countRecentFailures(string $ip, ?string $usernameNormalized, int $windowSeconds): int
    {
        $since = Clock::nowUtc()->modify('-' . $windowSeconds . ' seconds')->format('Y-m-d H:i:s');
        // Distinct placeholders required with native PDO prepares (MariaDB/mysqlnd).
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts
             WHERE succeeded = 0
               AND created_at >= :since
               AND (ip_address = :ip OR (:username_check IS NOT NULL AND username_normalized = :username_match))'
        );
        $statement->execute([
            'since' => $since,
            'ip' => $ip,
            'username_check' => $usernameNormalized,
            'username_match' => $usernameNormalized,
        ]);
        return (int) $statement->fetchColumn();
    }
}
