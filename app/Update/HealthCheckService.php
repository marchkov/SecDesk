<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Post-install health checks via the privileged tools/health-check.php script,
 * executed under the configured application runtime identity when possible.
 */
final class HealthCheckService
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly string $projectRoot,
        private readonly string $privilegedRoot,
        private readonly array $config = [],
    ) {
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public function verify(array $config, string $expectedVersion, int $expectedSchemaVersion): array
    {
        $script = $this->privilegedRoot . '/tools/health-check.php';
        $posix = str_replace('\\', '/', $script);
        if (str_contains($posix, '/storage/') || !is_file($script) || is_link($script)) {
            throw new RuntimeException(
                'Privileged health-check script missing. Run: php bin/update.php provision'
            );
        }
        PathGuard::assertNoSymlinkAncestors($script);

        $runtimeUser = (string) ($config['update']['runtime_user'] ?? ($this->config['update']['runtime_user'] ?? ''));
        $cmd = $this->buildCommand($script, $expectedVersion, $expectedSchemaVersion, $runtimeUser);

        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($cmd, $descriptor, $pipes, $this->projectRoot);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start health-check subprocess.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0) {
            throw new RuntimeException('Health check subprocess failed: ' . trim($stderr !== '' ? $stderr : $stdout));
        }
        $decoded = json_decode(trim($stdout), true);
        if (!is_array($decoded) || !isset($decoded['passed']) || !is_array($decoded['passed'])) {
            throw new RuntimeException('Health check subprocess returned invalid output.');
        }
        /** @var list<string> $passed */
        $passed = array_values(array_filter($decoded['passed'], static fn ($v): bool => is_string($v)));
        return $passed;
    }

    /**
     * @return list<string>
     */
    private function buildCommand(
        string $script,
        string $expectedVersion,
        int $expectedSchemaVersion,
        string $runtimeUser,
    ): array {
        $phpArgs = [
            PHP_BINARY,
            $script,
            $this->projectRoot,
            $expectedVersion,
            (string) $expectedSchemaVersion,
            $runtimeUser,
        ];
        if ($runtimeUser === '') {
            return $phpArgs;
        }
        if (function_exists('posix_geteuid') && function_exists('posix_getpwnam')) {
            $pw = posix_getpwnam($runtimeUser);
            if (is_array($pw) && (int) $pw['uid'] === (int) posix_geteuid()) {
                return $phpArgs;
            }
        }
        // Switch to runtime identity without password (deploy sudoers must allow `php`).
        // Use PATH `php` so CI/setup-php minor binaries (php8.4/php8.5) are not hard-coded.
        return [
            'sudo',
            '-n',
            '-u',
            $runtimeUser,
            '--',
            'php',
            $script,
            $this->projectRoot,
            $expectedVersion,
            (string) $expectedSchemaVersion,
            $runtimeUser,
        ];
    }
}
