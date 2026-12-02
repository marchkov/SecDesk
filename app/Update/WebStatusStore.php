<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Web-writable status mirror for Admin UI / prepare hand-off.
 * Never authoritative for recovery, locks, or privileged apply state.
 */
final class WebStatusStore
{
    public function __construct(
        private readonly string $path,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        if (!is_file($this->path) || is_link($this->path)) {
            return [];
        }
        $raw = file_get_contents($this->path);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $state
     */
    public function write(array $state): void
    {
        $state['authoritative'] = false;
        $state['updated_at'] = gmdate('c');
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to encode web update status.');
        }
        PathGuard::writeFileVerified($this->path, $json . "\n");
        chmod($this->path, 0640);
    }
}
