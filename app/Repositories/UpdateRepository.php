<?php

declare(strict_types=1);

namespace SecDesk\Repositories;

use PDO;
use SecDesk\Support\Clock;

final class UpdateRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed>|null $context
     */
    public function record(
        string $fromVersion,
        string $toVersion,
        string $source,
        string $status,
        ?string $recoveryId = null,
        ?array $context = null,
    ): void {
        $json = null;
        if ($context !== null) {
            // Never persist secrets/tokens.
            unset($context['token'], $context['authorization'], $context['password']);
            $encoded = json_encode($context, JSON_UNESCAPED_UNICODE);
            $json = is_string($encoded) ? $encoded : null;
        }
        $statement = $this->pdo->prepare(
            'INSERT INTO update_runs (
                from_version, to_version, source, status, recovery_id, context_json, created_at
             ) VALUES (
                :from_version, :to_version, :source, :status, :recovery_id, :context_json, :created_at
             )'
        );
        $statement->execute([
            'from_version' => $fromVersion,
            'to_version' => $toVersion,
            'source' => $source,
            'status' => $status,
            'recovery_id' => $recoveryId,
            'context_json' => $json,
            'created_at' => Clock::nowUtcString(),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function latest(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $statement = $this->pdo->query(
            'SELECT * FROM update_runs ORDER BY id DESC LIMIT ' . $limit
        );
        if ($statement === false) {
            return [];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    public function saveLastCheck(?string $availableVersion, string $source, string $channel): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO update_checks (available_version, source, channel, checked_at)
             VALUES (:available_version, :source, :channel, :checked_at)'
        );
        $statement->execute([
            'available_version' => $availableVersion,
            'source' => $source,
            'channel' => $channel,
            'checked_at' => Clock::nowUtcString(),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastCheck(): ?array
    {
        $statement = $this->pdo->query(
            'SELECT * FROM update_checks ORDER BY id DESC LIMIT 1'
        );
        if ($statement === false) {
            return null;
        }
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}
