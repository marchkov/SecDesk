<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Persistent updater state for interrupted recovery.
 */
final class UpdateStateStore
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
        if (!is_file($this->path)) {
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
        $dir = dirname($this->path);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create update state directory.');
        }
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to encode update state.');
        }
        $tmp = $this->path . '.tmp';
        if (file_put_contents($tmp, $json) === false || !rename($tmp, $this->path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to persist update state.');
        }
        chmod($this->path, 0640);
    }

    public function clear(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
