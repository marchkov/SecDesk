<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Post-install health checks via the privileged tools/health-check.php script,
 * executed under the configured application runtime identity.
 *
 * Cross-identity execution never falls back to the deploy user. Modes:
 * 1. Current euid already is update.runtime_user → direct PHP.
 * 2. update.health_check_runner → absolute helper that switches to runtime (preferred).
 * 3. update.health_check_allow_sudo → explicit narrowly-invoked `sudo -n -u runtime -- <php> <script> …`
 *    (operators must constrain sudoers to that script; unrestricted php via sudo is not required by SecDesk).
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
     * Fail closed before maintenance / backup / mutation when the runtime health check cannot run.
     *
     * @param array<string, mixed> $config
     */
    public function assertReady(array $config): void
    {
        $script = $this->scriptPath();
        $runtimeUser = $this->runtimeUser($config);
        $this->buildCommand($script, '0', 0, $runtimeUser, $config);
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public function verify(array $config, string $expectedVersion, int $expectedSchemaVersion): array
    {
        $script = $this->scriptPath();
        $runtimeUser = $this->runtimeUser($config);
        $cmd = $this->buildCommand($script, $expectedVersion, $expectedSchemaVersion, $runtimeUser, $config);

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
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public function buildCommand(
        string $script,
        string $expectedVersion,
        int $expectedSchemaVersion,
        string $runtimeUser,
        array $config,
    ): array {
        $php = $this->resolvePhpBinary();
        $phpArgs = [
            $php,
            $script,
            $this->projectRoot,
            $expectedVersion,
            (string) $expectedSchemaVersion,
            $runtimeUser,
        ];

        if (PHP_OS_FAMILY === 'Windows') {
            return $phpArgs;
        }

        if ($runtimeUser === '') {
            throw new RuntimeException(
                'update.runtime_user is required for health checks on Linux '
                . '(must match the PHP-FPM pool user).'
            );
        }

        if ($this->isCurrentUser($runtimeUser)) {
            return $phpArgs;
        }

        $runner = $this->configuredRunner($config);
        if ($runner !== null) {
            $this->assertSafeRunner($runner);
            return array_merge([$runner], $phpArgs);
        }

        if ($this->allowSudo($config)) {
            // Absolute php + absolute privileged script only; do not invoke bare `php` from PATH.
            return array_merge(
                ['sudo', '-n', '-u', $runtimeUser, '--'],
                $phpArgs
            );
        }

        throw new RuntimeException(
            'Health check cannot run as update.runtime_user=' . $runtimeUser
            . ' from the current process identity. Configure update.health_check_runner '
            . '(setuid/setpriv helper; see docs/updater.md) so the check executes as the '
            . 'real PHP-FPM user. Do not substitute the deploy user. Optional: set '
            . 'update.health_check_allow_sudo=true with a sudoers rule limited to this '
            . 'health-check.php path (never grant unrestricted sudo/php to deploy).'
        );
    }

    private function scriptPath(): string
    {
        $script = $this->privilegedRoot . '/tools/health-check.php';
        $posix = str_replace('\\', '/', $script);
        if (str_contains($posix, '/storage/') || !is_file($script) || is_link($script)) {
            throw new RuntimeException(
                'Privileged health-check script missing. Run: php bin/update.php provision'
            );
        }
        PathGuard::assertNoSymlinkAncestors($script);
        return $script;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function runtimeUser(array $config): string
    {
        $fromConfig = $config['update']['runtime_user'] ?? ($this->config['update']['runtime_user'] ?? '');
        return is_string($fromConfig) ? $fromConfig : '';
    }

    /**
     * @param array<string, mixed> $config
     */
    private function configuredRunner(array $config): ?string
    {
        $runner = $config['update']['health_check_runner']
            ?? ($this->config['update']['health_check_runner'] ?? null);
        if (!is_string($runner) || trim($runner) === '') {
            return null;
        }
        return $runner;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function allowSudo(array $config): bool
    {
        $flag = $config['update']['health_check_allow_sudo']
            ?? ($this->config['update']['health_check_allow_sudo'] ?? false);
        if (is_bool($flag)) {
            return $flag;
        }
        if (is_string($flag)) {
            return $flag === '1' || strcasecmp($flag, 'true') === 0;
        }
        return false;
    }

    private function isCurrentUser(string $runtimeUser): bool
    {
        if (!function_exists('posix_geteuid') || !function_exists('posix_getpwnam')) {
            return false;
        }
        $pw = posix_getpwnam($runtimeUser);
        return is_array($pw) && (int) $pw['uid'] === (int) posix_geteuid();
    }

    private function resolvePhpBinary(): string
    {
        $php = PHP_BINARY;
        if (is_file($php) && !is_link($php)) {
            return $php;
        }
        // Fallback when PHP_BINARY is a wrapper unreadable after identity switch.
        return 'php';
    }

    private function assertSafeRunner(string $runner): void
    {
        if (!str_starts_with($runner, '/')) {
            throw new RuntimeException('update.health_check_runner must be an absolute path.');
        }
        $posix = str_replace('\\', '/', $runner);
        if (str_contains($posix, '/storage/')) {
            throw new RuntimeException('update.health_check_runner must not live under storage/.');
        }
        if (!is_file($runner) || is_link($runner)) {
            throw new RuntimeException(
                'update.health_check_runner is missing or a symlink: ' . $runner
            );
        }
        PathGuard::assertNoSymlinkAncestors($runner);
        if (!is_executable($runner)) {
            throw new RuntimeException('update.health_check_runner is not executable: ' . $runner);
        }
    }
}
