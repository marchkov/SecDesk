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
 * 2. update.health_check_allow_sudo → narrowly-invoked
 *    `sudo -n -u <runtime> -- <absolute-php> <health-check.php> …`
 *    (AlmaLinux / hosts without setuid: constrain sudoers to that exact command).
 * 3. update.health_check_runner → absolute non-setuid helper that itself performs a
 *    narrowly scoped identity switch (must not be a generic setuid binary).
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
     * Execute a readiness probe as runtime_user and verify the effective UID
     * before maintenance / backup / mutation.
     *
     * @param array<string, mixed> $config
     */
    public function assertReady(array $config): void
    {
        $script = $this->scriptPath();
        $runtimeUser = $this->runtimeUser($config);
        $expectedUid = $this->expectedRuntimeUid($runtimeUser);
        $cmd = $this->buildReadyCommand($script, $runtimeUser, $config);
        $decoded = $this->runJsonCommand($cmd, 'Health-check readiness probe failed: ');

        if (($decoded['ready'] ?? false) !== true) {
            throw new RuntimeException('Health-check readiness probe did not report ready=true.');
        }
        if ($expectedUid !== null) {
            $reported = $decoded['uid'] ?? null;
            if (!is_int($reported) && !(is_string($reported) && ctype_digit($reported))) {
                throw new RuntimeException('Health-check readiness probe did not report a numeric uid.');
            }
            if ((int) $reported !== $expectedUid) {
                throw new RuntimeException(
                    'Health-check readiness probe ran as uid=' . (string) $reported
                    . ' but update.runtime_user=' . $runtimeUser . ' is uid=' . $expectedUid
                    . '. Refusing to continue (deploy identity must not substitute for runtime).'
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public function verify(array $config, string $expectedVersion, int $expectedSchemaVersion): array
    {
        $script = $this->scriptPath();
        $runtimeUser = $this->runtimeUser($config);
        $expectedUid = $this->expectedRuntimeUid($runtimeUser);
        $cmd = $this->buildVerifyCommand(
            $script,
            $expectedVersion,
            $expectedSchemaVersion,
            $runtimeUser,
            $config
        );
        $decoded = $this->runJsonCommand($cmd, 'Health check subprocess failed: ');
        if ($expectedUid !== null) {
            $reported = $decoded['uid'] ?? null;
            if (is_int($reported) || (is_string($reported) && ctype_digit($reported))) {
                if ((int) $reported !== $expectedUid) {
                    throw new RuntimeException(
                        'Health check effective uid mismatch for update.runtime_user=' . $runtimeUser
                    );
                }
            }
        }
        if (!isset($decoded['passed']) || !is_array($decoded['passed'])) {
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
    public function buildReadyCommand(string $script, string $runtimeUser, array $config): array
    {
        return $this->wrapForRuntime(
            [
                $this->resolvePhpBinary($config),
                $script,
                '--ready',
                $this->projectRoot,
                $runtimeUser,
            ],
            $runtimeUser,
            $config
        );
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public function buildVerifyCommand(
        string $script,
        string $expectedVersion,
        int $expectedSchemaVersion,
        string $runtimeUser,
        array $config,
    ): array {
        return $this->wrapForRuntime(
            [
                $this->resolvePhpBinary($config),
                $script,
                $this->projectRoot,
                $expectedVersion,
                (string) $expectedSchemaVersion,
                $runtimeUser,
            ],
            $runtimeUser,
            $config
        );
    }

    /**
     * @deprecated Use buildVerifyCommand()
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
        return $this->buildVerifyCommand(
            $script,
            $expectedVersion,
            $expectedSchemaVersion,
            $runtimeUser,
            $config
        );
    }

    /**
     * @param list<string> $phpArgs
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private function wrapForRuntime(array $phpArgs, string $runtimeUser, array $config): array
    {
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
            $this->assertSafeRunner($runner, $config);
            return array_merge([$runner], $phpArgs);
        }

        if ($this->allowSudo($config)) {
            $php = $phpArgs[0];
            if (!str_starts_with($php, '/')) {
                throw new RuntimeException(
                    'update.health_check_php must be an absolute path when health_check_allow_sudo is enabled '
                    . '(sudoers must match that path exactly).'
                );
            }
            return array_merge(
                ['sudo', '-n', '-u', $runtimeUser, '--'],
                $phpArgs
            );
        }

        throw new RuntimeException(
            'Health check cannot run as update.runtime_user=' . $runtimeUser
            . ' from the current process identity. On AlmaLinux install a narrowly scoped sudoers '
            . 'rule and set update.health_check_allow_sudo=true with update.health_check_php '
            . '(absolute). Alternatively set update.health_check_runner to a non-setuid host helper '
            . 'that performs the same scoped switch. Do not substitute the deploy user; '
            . 'do not grant unrestricted sudo/php. See docs/updater.md § AlmaLinux health check.'
        );
    }

    /**
     * @param list<string> $cmd
     * @return array<string, mixed>
     */
    private function runJsonCommand(array $cmd, string $errorPrefix): array
    {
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
            throw new RuntimeException($errorPrefix . trim($stderr !== '' ? $stderr : $stdout));
        }
        try {
            $decoded = json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException(
                'Health-check subprocess returned invalid JSON: ' . $e->getMessage()
            );
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Health-check subprocess returned invalid output.');
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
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

    private function expectedRuntimeUid(string $runtimeUser): ?int
    {
        if ($runtimeUser === '' || !function_exists('posix_getpwnam') || PHP_OS_FAMILY === 'Windows') {
            return null;
        }
        $pw = posix_getpwnam($runtimeUser);
        if (!is_array($pw)) {
            throw new RuntimeException('update.runtime_user does not resolve on this host: ' . $runtimeUser);
        }
        return (int) $pw['uid'];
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

    /**
     * @param array<string, mixed> $config
     */
    private function resolvePhpBinary(array $config): string
    {
        $configured = $config['update']['health_check_php']
            ?? ($this->config['update']['health_check_php'] ?? null);
        if (is_string($configured) && $configured !== '') {
            if (!str_starts_with($configured, '/')) {
                throw new RuntimeException('update.health_check_php must be an absolute path.');
            }
            if (!is_file($configured) || is_link($configured)) {
                throw new RuntimeException('update.health_check_php is missing or a symlink: ' . $configured);
            }
            PathGuard::assertNoSymlinkAncestors($configured);
            return $configured;
        }
        $php = PHP_BINARY;
        if (is_file($php) && !is_link($php) && str_starts_with($php, '/')) {
            return $php;
        }
        if ($this->allowSudo($config)) {
            throw new RuntimeException(
                'Set update.health_check_php to the absolute PHP CLI path that matches sudoers '
                . '(e.g. /usr/bin/php).'
            );
        }
        return is_file($php) && !is_link($php) ? $php : 'php';
    }

    /**
     * @param array<string, mixed> $config
     */
    private function assertSafeRunner(string $runner, array $config): void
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

        $perms = fileperms($runner);
        if ($perms === false) {
            throw new RuntimeException('Unable to read permissions for health_check_runner.');
        }
        // Reject generic setuid/setgid helpers — AlmaLinux should use scoped sudoers instead.
        if (($perms & 04000) === 04000 || ($perms & 02000) === 02000) {
            throw new RuntimeException(
                'update.health_check_runner must not be setuid/setgid. '
                . 'Use a narrowly scoped sudoers rule (update.health_check_allow_sudo) instead.'
            );
        }
        if (($perms & 0022) !== 0) {
            throw new RuntimeException(
                'update.health_check_runner must not be group- or world-writable: ' . $runner
            );
        }

        $owner = @fileowner($runner);
        $deployName = $config['update']['deploy_user'] ?? ($this->config['update']['deploy_user'] ?? null);
        $deployUid = null;
        if (is_string($deployName) && $deployName !== '' && function_exists('posix_getpwnam')) {
            $pw = posix_getpwnam($deployName);
            if (is_array($pw)) {
                $deployUid = (int) $pw['uid'];
            }
        }
        if (!is_int($owner) || ($owner !== 0 && ($deployUid === null || $owner !== $deployUid))) {
            throw new RuntimeException(
                'update.health_check_runner must be owned by root or update.deploy_user: ' . $runner
            );
        }

        $this->assertPathAndAncestorsNotWritableByRuntime($runner, $config);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function assertPathAndAncestorsNotWritableByRuntime(string $path, array $config): void
    {
        $identity = $this->resolveRuntimeIdentity($config);
        $current = $path;
        for ($i = 0; $i < 64; $i++) {
            if ((is_dir($current) || is_file($current)) && !is_link($current)) {
                if ($this->isEffectivelyWritableByRuntime($current, $identity)) {
                    throw new RuntimeException(
                        'health_check_runner path or ancestor is writable by update.runtime_user: '
                        . $current
                    );
                }
            }
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            $current = $parent;
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return array{uid:?int,gid:?int,gids:list<int>,name:?string}
     */
    private function resolveRuntimeIdentity(array $config): array
    {
        $name = $this->runtimeUser($config);
        if ($name === '' || !function_exists('posix_getpwnam')) {
            return ['uid' => null, 'gid' => null, 'gids' => [], 'name' => $name !== '' ? $name : null];
        }
        $pw = posix_getpwnam($name);
        if (!is_array($pw)) {
            throw new RuntimeException('update.runtime_user does not resolve on this host: ' . $name);
        }
        $uid = (int) $pw['uid'];
        $gid = (int) $pw['gid'];
        $gids = [$gid];
        if (function_exists('posix_getgrouplist')) {
            $list = @posix_getgrouplist($name, $gid);
            if (is_array($list)) {
                foreach ($list as $extra) {
                    if (is_int($extra) || ctype_digit((string) $extra)) {
                        $gids[] = (int) $extra;
                    }
                }
            }
        }
        return [
            'uid' => $uid,
            'gid' => $gid,
            'gids' => array_values(array_unique($gids)),
            'name' => $name,
        ];
    }

    /**
     * @param array{uid:?int,gid:?int,gids?:list<int>,name:?string} $identity
     */
    private function isEffectivelyWritableByRuntime(string $path, array $identity): bool
    {
        $perms = fileperms($path);
        if ($perms === false) {
            return false;
        }
        $mode = $perms & 0777;
        $uid = $identity['uid'];
        $gids = $identity['gids'] ?? [];
        $owner = @fileowner($path);
        $group = @filegroup($path);

        if (($mode & 0002) === 0002) {
            $sticky = ($perms & 01000) === 01000;
            if (!$sticky) {
                return true;
            }
            if ($uid !== null && is_int($owner) && $owner === $uid) {
                return true;
            }
        }
        if ($uid === null) {
            return false;
        }
        if (is_int($owner) && $owner === $uid && ($mode & 0200) === 0200) {
            return true;
        }
        if (is_int($group) && ($mode & 0020) === 0020 && in_array($group, $gids, true)) {
            return true;
        }
        return false;
    }
}
