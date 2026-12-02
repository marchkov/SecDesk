<?php

declare(strict_types=1);

namespace SecDesk\Repositories;

use PDO;
use SecDesk\Support\Clock;

final class SettingsRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT setting_value FROM settings WHERE setting_key = :key LIMIT 1'
        );
        $statement->execute(['key' => $key]);
        $value = $statement->fetchColumn();
        if ($value === false) {
            return $default;
        }
        return (string) $value;
    }

    public function set(string $key, string $value): void
    {
        $existing = $this->get($key);
        if ($existing === null) {
            $statement = $this->pdo->prepare(
                'INSERT INTO settings (setting_key, setting_value, updated_at)
                 VALUES (:key, :value, :updated_at)'
            );
            $statement->execute([
                'key' => $key,
                'value' => $value,
                'updated_at' => Clock::nowUtcString(),
            ]);
            return;
        }

        $statement = $this->pdo->prepare(
            'UPDATE settings SET setting_value = :value, updated_at = :updated_at
             WHERE setting_key = :key'
        );
        $statement->execute([
            'value' => $value,
            'updated_at' => Clock::nowUtcString(),
            'key' => $key,
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        $statement = $this->pdo->query('SELECT setting_key, setting_value FROM settings');
        if ($statement === false) {
            return [];
        }
        $out = [];
        foreach ($statement->fetchAll() as $row) {
            if (is_array($row)) {
                $out[(string) $row['setting_key']] = (string) $row['setting_value'];
            }
        }
        return $out;
    }
}
