<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Tests\Support\FoundationHarness;
use SecDesk\Tests\Support\UpdateBundleFactory;
use SecDesk\Update\OfflinePackageProvider;
use SecDesk\Update\WriterGate;

/**
 * Linux dual-identity updater acceptance (deploy vs runtime). Skips on Windows / missing sudo users.
 */
final class UpdateIdentityLinuxTest extends TestCase
{
    private ?FoundationHarness $harness = null;

    protected function setUp(): void
    {
        putenv('SECDESK_ALLOW_INSECURE_INSTALL=1');
        if (PHP_OS_FAMILY === 'Windows' || !extension_loaded('sodium') || !function_exists('posix_getpwnam')) {
            $this->markTestSkipped('Linux + sodium + posix required.');
        }
        $deploy = getenv('SECDESK_TEST_DEPLOY_USER') ?: 'secdesk-deploy';
        $runtime = getenv('SECDESK_TEST_RUNTIME_USER') ?: 'secdesk-www';
        if (!is_array(@posix_getpwnam($deploy)) || !is_array(@posix_getpwnam($runtime))) {
            $this->markTestSkipped('Test users not provisioned (secdesk-deploy / secdesk-www).');
        }
        $this->harness = new FoundationHarness();
    }

    protected function tearDown(): void
    {
        $this->harness?->cleanup();
    }

    #[Group('sqlite')]
    #[Group('identity')]
    public function testSeparateIdentitiesOfflineApplyAndWriterDrain(): void
    {
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $deploy = (string) (getenv('SECDESK_TEST_DEPLOY_USER') ?: 'secdesk-deploy');
        $runtime = (string) (getenv('SECDESK_TEST_RUNTIME_USER') ?: 'secdesk-www');

        if (!is_file($harness->root() . '/resources/update/recovery-engine.php')) {
            $this->copyTree(dirname(__DIR__) . '/resources', $harness->root() . '/resources');
        }

        $installed = $harness->installSqlite('IdAdmin', 'IdAdminPassword12!');
        $config = $installed['config'];
        $config['app']['version'] = '0.1.0-alpha.2';
        $config['update'] = [
            'channel' => 'alpha',
            'public_key_path' => $harness->root() . '/config/keys/secdesk-release.pub',
            'privileged_root' => $harness->root() . '/var/secdesk-update',
            'drain_seconds' => 2,
            'deploy_user' => $deploy,
            'runtime_user' => $runtime,
            'online_enabled' => false,
        ];
        file_put_contents($harness->root() . '/config/config.php', '<?php return ' . var_export($config, true) . ';');

        $bundle = UpdateBundleFactory::build(
            dirname(__DIR__),
            $harness->root() . '/storage/updates/bundle',
            '0.1.0-alpha.3',
            'alpha',
            5,
            UpdateBundleFactory::successfulMarkerFiles('0.1.0-alpha.3')
        );
        UpdateBundleFactory::writePublicKey($config['update']['public_key_path'], $bundle['public']);

        $import = new OfflinePackageProvider($harness->root() . '/storage/updates/inbox/import');
        $import->importUploadedFiles($bundle['zip'], $bundle['manifest'], $bundle['signature'], '0.1.0-alpha.3');

        $priv = $harness->root() . '/var/secdesk-update';
        // Provision as the CI runner, then hand ownership to deploy:runtime for the dual-identity exercise.
        $this->runAs('root', 'php ' . escapeshellarg($harness->root() . '/bin/update.php') . ' provision');
        $this->runAs('root', 'chown -R ' . escapeshellarg($deploy) . ':' . escapeshellarg($runtime) . ' ' . escapeshellarg($harness->root()));
        $this->runAs('root', 'chmod 750 ' . escapeshellarg($priv));
        $this->runAs('root', 'chmod 660 ' . escapeshellarg($priv . '/writers.lock'));
        $this->runAs('root', 'chmod 640 ' . escapeshellarg($priv . '/maintenance.json'));
        $this->runAs('root', 'chmod -R u+rwX,g+rwX ' . escapeshellarg($harness->root() . '/storage'));
        $this->runAs('root', 'chmod -R u+rwX ' . escapeshellarg($harness->root() . '/app') . ' '
            . escapeshellarg($harness->root() . '/bin') . ' '
            . escapeshellarg($harness->root() . '/public') . ' '
            . escapeshellarg($harness->root() . '/vendor') . ' '
            . escapeshellarg($harness->root() . '/config'));

        $prepareJson = $this->runAs(
            $deploy,
            'php ' . escapeshellarg($harness->root() . '/bin/update.php') . ' prepare --version=0.1.0-alpha.3 --offline'
        );
        $this->assertStringContainsString('prepared', $prepareJson);
        $prepared = json_decode($prepareJson, true);
        $this->assertIsArray($prepared);
        $planId = (string) ($prepared['plan']['id'] ?? '');
        $this->assertNotSame('', $planId);

        $gate = new WriterGate($priv . '/writers.lock');
        $gate->acquireExclusive(1);
        $sharedCode = $this->runAs(
            $runtime,
            'php -r ' . escapeshellarg(
                '$h=fopen(' . var_export($priv . '/writers.lock', true) . ',"r");'
                . 'exit(flock($h, LOCK_SH|LOCK_NB)?0:1);'
            ),
            expectZero: false
        );
        $this->assertNotSame(0, $sharedCode);
        $gate->release();

        $applyJson = $this->runAs(
            $deploy,
            'php ' . escapeshellarg($harness->root() . '/bin/update.php') . ' apply --plan=' . escapeshellarg($planId)
        );
        $this->assertStringContainsString('succeeded', $applyJson);
        $this->assertFileExists($harness->root() . '/docs/UPDATE_MARKER.txt');

        $sharedOkCode = $this->runAs(
            $runtime,
            'php -r ' . escapeshellarg(
                '$h=fopen(' . var_export($priv . '/writers.lock', true) . ',"r");'
                . 'exit(flock($h, LOCK_SH|LOCK_NB)?0:1);'
            ),
            expectZero: false
        );
        $this->assertSame(0, $sharedOkCode);
    }

    private function runAs(string $user, string $command, bool $expectZero = true): string
    {
        $full = 'sudo -n -u ' . escapeshellarg($user) . ' -- bash -lc ' . escapeshellarg($command) . ' 2>&1';
        $out = [];
        $code = 0;
        exec($full, $out, $code);
        $text = implode("\n", $out);
        if ($expectZero) {
            if ($code !== 0) {
                $this->fail("Command as {$user} failed ({$code}): {$text}");
            }
            return $text;
        }
        return (string) $code;
    }

    private function copyTree(string $from, string $to): void
    {
        if (!is_dir($to)) {
            mkdir($to, 0770, true);
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $dest = $to . '/' . $iterator->getSubPathName();
            if ($item->isDir()) {
                if (!is_dir($dest)) {
                    mkdir($dest, 0770, true);
                }
            } else {
                $dir = dirname($dest);
                if (!is_dir($dir)) {
                    mkdir($dir, 0770, true);
                }
                copy($item->getPathname(), $dest);
            }
        }
    }
}
