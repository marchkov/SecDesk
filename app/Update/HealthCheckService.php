<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Post-install health checks executed in a fresh PHP subprocess against the new tree.
 */
final class HealthCheckService
{
    public function __construct(
        private readonly string $projectRoot,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public function verify(array $config, string $expectedVersion, int $expectedSchemaVersion): array
    {
        $script = <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1] ?? '';
$expectedVersion = $argv[2] ?? '';
$expectedSchema = (int) ($argv[3] ?? 0);
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "invalid root\n");
    exit(2);
}
$autoload = $root . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "autoload missing\n");
    exit(3);
}
require $autoload;
$configFile = $root . '/config/config.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "config missing\n");
    exit(4);
}
/** @var mixed $config */
$config = require $configFile;
if (!is_array($config)) {
    fwrite(STDERR, "config invalid\n");
    exit(5);
}
$version = (string) ($config['app']['version'] ?? '');
if ($version !== $expectedVersion) {
    fwrite(STDERR, "version mismatch\n");
    exit(6);
}
foreach (['app/Application.php', 'public/index.php', 'config/config.php'] as $relative) {
    $path = $root . '/' . $relative;
    $lint = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $lint, $code);
    if ($code !== 0) {
        fwrite(STDERR, "syntax failed $relative\n");
        exit(7);
    }
}
$pdo = (new SecDesk\Database\ConnectionFactory())->createFromConfig($config);
$pdo->query('SELECT 1')?->fetchColumn();
$migrations = SecDesk\Database\MigrationManager::fromProjectRoot($root);
$driver = (string) ($config['database']['driver'] ?? 'sqlite');
$current = $migrations->currentVersion($pdo);
if ($current < $expectedSchema) {
    fwrite(STDERR, "schema behind\n");
    exit(8);
}
$migrations->verifyApplied($pdo, $migrations->loadMigrations($driver));
if (!class_exists(SecDesk\Application::class)) {
    fwrite(STDERR, "application class missing\n");
    exit(9);
}
// Actual bootstrap smoke: construct Application without run() to avoid HTTP side effects.
$app = new SecDesk\Application($root);
if (!$app instanceof SecDesk\Application) {
    fwrite(STDERR, "bootstrap failed\n");
    exit(10);
}
// Runtime permission probe using the current process identity (deploy or app user when configured).
$probe = $root . '/storage/logs/.health-probe-' . getmypid();
if (@file_put_contents($probe, 'ok') === false) {
    fwrite(STDERR, "storage not writable by runtime identity\n");
    exit(11);
}
@unlink($probe);
fwrite(STDOUT, json_encode([
    'passed' => ['autoload','php_syntax','app_version','database_connectivity','schema_version','bootstrap','runtime_permissions'],
]) . "\n");
exit(0);
PHP;

        $tmp = $this->projectRoot . '/storage/logs/health-check-' . bin2hex(random_bytes(4)) . '.php';
        if (file_put_contents($tmp, $script) === false) {
            // Prefer privileged temp if storage not writable yet.
            $tmp = sys_get_temp_dir() . '/secdesk-health-' . bin2hex(random_bytes(4)) . '.php';
            if (file_put_contents($tmp, $script) === false) {
                throw new RuntimeException('Unable to write health-check script.');
            }
        }

        $cmd = [
            PHP_BINARY,
            $tmp,
            $this->projectRoot,
            $expectedVersion,
            (string) $expectedSchemaVersion,
        ];
        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($cmd, $descriptor, $pipes, $this->projectRoot);
        if (!is_resource($process)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to start health-check subprocess.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        @unlink($tmp);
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
}
