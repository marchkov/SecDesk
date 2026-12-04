<?php

declare(strict_types=1);

namespace SecDesk\Repositories;

use PDO;
use SecDesk\Support\Clock;
use SecDesk\Support\PageWindow;

final class AuditRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed>|null $context Never include secrets/passwords.
     */
    public function write(
        ?int $actorUserId,
        string $action,
        ?string $targetType = null,
        ?string $targetId = null,
        ?string $ip = null,
        ?array $context = null
    ): void {
        $json = null;
        if ($context !== null) {
            $encoded = json_encode($context, JSON_UNESCAPED_UNICODE);
            $json = is_string($encoded) ? $encoded : null;
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO audit_log (
                actor_user_id, action, target_type, target_id, ip_address, context_json, created_at
             ) VALUES (
                :actor_user_id, :action, :target_type, :target_id, :ip_address, :context_json, :created_at
             )'
        );
        $statement->execute([
            'actor_user_id' => $actorUserId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'ip_address' => $ip,
            'context_json' => $json,
            'created_at' => Clock::nowUtcString(),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function latest(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $statement = $this->pdo->query(
            'SELECT a.*, u.username AS actor_username
             FROM audit_log a
             LEFT JOIN users u ON u.id = a.actor_user_id
             ORDER BY a.id DESC
             LIMIT ' . $limit
        );
        if ($statement === false) {
            return [];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();
        return $rows;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{rows:list<array<string,mixed>>,page:int,pages:int,per_page:int,total:int,offset:int,from:int,to:int}
     */
    public function page(array $query): array
    {
        $count = $this->pdo->query('SELECT COUNT(*) FROM audit_log');
        $total = $count === false ? 0 : (int) $count->fetchColumn();
        $window = PageWindow::slice($total, PageWindow::number($query['page'] ?? 1), PageWindow::size($query['per_page'] ?? null));
        $statement = $this->pdo->query(
            'SELECT a.*, u.username AS actor_username
             FROM audit_log a
             LEFT JOIN users u ON u.id = a.actor_user_id
             ORDER BY a.id DESC
             LIMIT ' . $window['per_page'] . ' OFFSET ' . $window['offset']
        );
        if ($statement === false) {
            return ['rows' => []] + $window;
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return ['rows' => $rows] + $window;
    }
}
