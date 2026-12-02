<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * SecDesk-only maintenance state (does not affect other hosted applications).
 */
final class MaintenanceService
{
    public function __construct(
        private readonly string $statePath,
    ) {
    }

    public function enable(string $reason, string $phase): void
    {
        $this->write([
            'enabled' => true,
            'reason' => $reason,
            'phase' => $phase,
            'since' => gmdate('c'),
        ]);
    }

    public function disable(): void
    {
        $this->write([
            'enabled' => false,
            'reason' => null,
            'phase' => null,
            'since' => null,
        ]);
    }

    public function isEnabled(): bool
    {
        return (bool) ($this->read()['enabled'] ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return $this->read();
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        if (!is_file($this->statePath)) {
            return ['enabled' => false];
        }
        $raw = file_get_contents($this->statePath);
        if (!is_string($raw) || $raw === '') {
            return ['enabled' => false];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : ['enabled' => false];
    }

    /**
     * @param array<string, mixed> $state
     */
    private function write(array $state): void
    {
        $dir = dirname($this->statePath);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create maintenance state directory.');
        }
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to encode maintenance state.');
        }
        $tmp = $this->statePath . '.tmp';
        if (file_put_contents($tmp, $json) === false) {
            throw new RuntimeException('Unable to write maintenance state.');
        }
        if (!rename($tmp, $this->statePath)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to publish maintenance state.');
        }
        chmod($this->statePath, 0640);
    }
}
