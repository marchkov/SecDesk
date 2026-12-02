<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * SecDesk-only maintenance state. Authoritative file is privileged; a web mirror
 * keeps public/index.php working during code replacement. Invalid state fails closed.
 */
final class MaintenanceService
{
    public function __construct(
        private readonly string $privilegedPath,
        private readonly ?string $webMirrorPath = null,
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

    /**
     * Drain in-flight writers after maintenance is enabled.
     */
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
            // Fall back to web mirror only to detect fail-closed / stuck maintenance.
            if ($this->webMirrorPath !== null && is_file($this->webMirrorPath)) {
                return $this->decodeFailClosed($this->webMirrorPath);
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
        if ($this->webMirrorPath !== null) {
            try {
                PathGuard::writeFileVerified($this->webMirrorPath, $json . "\n");
                chmod($this->webMirrorPath, 0640);
            } catch (\Throwable) {
                // Privileged write succeeded; mirror best-effort for HTTP gate.
            }
        }
    }
}
