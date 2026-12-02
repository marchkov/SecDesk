<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * SecDesk-only maintenance state.
 * Authoritative file lives only under the privileged root (group-readable for PHP-FPM).
 * Web-writable mirrors are never consulted and never used as a gate.
 */
final class MaintenanceService
{
    public function __construct(
        private readonly string $privilegedPath,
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
        return (bool) ($this->status()['enabled'] ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return $this->readAuthoritative();
    }

    public function drainWriters(WriterGate $gate, int $drainSeconds): void
    {
        $gate->acquireExclusive($drainSeconds);
    }

    /**
     * @return array<string, mixed>
     */
    private function readAuthoritative(): array
    {
        if (!is_file($this->privilegedPath)) {
            // Missing authoritative file while updater is expected → fail closed if parent exists.
            $dir = dirname($this->privilegedPath);
            if (is_dir($dir)) {
                return [
                    'enabled' => true,
                    'reason' => 'Authoritative maintenance file missing (fail closed).',
                    'phase' => 'fail_closed',
                    'since' => gmdate('c'),
                ];
            }
            return ['enabled' => false];
        }
        return $this->decodeFailClosed($this->privilegedPath);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeFailClosed(string $path): array
    {
        if (is_link($path)) {
            return [
                'enabled' => true,
                'reason' => 'Maintenance state path is a symlink (fail closed).',
                'phase' => 'fail_closed',
                'since' => gmdate('c'),
            ];
        }
        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return [
                'enabled' => true,
                'reason' => 'Maintenance state unreadable (fail closed).',
                'phase' => 'fail_closed',
                'since' => gmdate('c'),
            ];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !array_key_exists('enabled', $data)) {
            return [
                'enabled' => true,
                'reason' => 'Maintenance state invalid (fail closed).',
                'phase' => 'fail_closed',
                'since' => gmdate('c'),
            ];
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function write(array $state): void
    {
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to encode maintenance state.');
        }
        PathGuard::writeFileVerified($this->privilegedPath, $json . "\n");
        chmod($this->privilegedPath, 0640);
    }
}
