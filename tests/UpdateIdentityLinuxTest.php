<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Tests\Support\DualIdentityLayout;
use SecDesk\Tests\Support\FoundationHarness;
use SecDesk\Tests\Support\UpdateBundleFactory;
use SecDesk\Update\OfflinePackageProvider;

/**
 * Linux dual-identity updater acceptance (deploy vs runtime).
 *
 * Prerequisites (all required; otherwise tests skip):
 * - Linux + ext-sodium + posix
 * - Users SECDESK_TEST_DEPLOY_USER / SECDESK_TEST_RUNTIME_USER (default secdesk-deploy / secdesk-www)
 * - Passwordless root sudo for DualIdentityLayout chown/chmod (CI only)
 * - Cross-identity health check: SECDESK_HEALTH_CHECK_ALLOW_SUDO=1 + SECDESK_HEALTH_CHECK_PHP
 *   (narrow sudoers for health-check.php only) or a non-setuid SECDESK_HEALTH_CHECK_RUNNER
 *
 * AlmaLinux UAT: exclude the identity group; use scoped sudoers from
 * resources/update/secdesk-health-sudoers.almalinux.example (no generic setuid).
 */
final class UpdateIdentityLinuxTest extends TestCase
{
    private ?FoundationHarness $harness = null;

    protected function setUp(): void
    {
        putenv('SECDESK_ALLOW_INSECURE_INSTALL=1');
        if (PHP_OS_FAMILY === 'Windows' || !extension_loaded('sodium') || !function_exists('posix_getpwnam')) {
            $this->markTestSkipped('Linux + sodium + posix required for identity group tests.');
        }
        $deploy = getenv('SECDESK_TEST_DEPLOY_USER') ?: 'secdesk-deploy';
        $runtime = getenv('SECDESK_TEST_RUNTIME_USER') ?: 'secdesk-www';
        if (!is_array(@posix_getpwnam($deploy)) || !is_array(@posix_getpwnam($runtime))) {
            $this->markTestSkipped(
                'Identity users not provisioned (need SECDESK_TEST_DEPLOY_USER / SECDESK_TEST_RUNTIME_USER).'
            );
        }
        if (!DualIdentityLayout::canSudoRoot()) {
            $this->markTestSkipped(
                'Passwordless root sudo required for DualIdentityLayout (CI). '
                . 'Production hosts should use update.health_check_runner instead.'
            );
        }
        $runner = getenv('SECDESK_HEALTH_CHECK_RUNNER');
        $allowSudo = getenv('SECDESK_HEALTH_CHECK_ALLOW_SUDO');
        $hasRunner = is_string($runner) && $runner !== '' && is_executable($runner);
        $hasAllowSudo = is_string($allowSudo)
            && ($allowSudo === '1' || strcasecmp($allowSudo, 'true') === 0);
        if (!$hasRunner && !$hasAllowSudo) {
            $this->markTestSkipped(
                'Cross-identity health check requires SECDESK_HEALTH_CHECK_RUNNER or '
                . 'SECDESK_HEALTH_CHECK_ALLOW_SUDO=1 (see docs/updater.md).'
            );
        }
        $this->harness = new FoundationHarness();
    }

    protected function tearDown(): void
    {
        if ($this->harness === null) {
            return;
        }
        $root = $this->harness->root();
        // Apply/runtime may leave storage owned by deploy:runtime without o+rx for the runner.
        if (PHP_OS_FAMILY !== 'Windows' && is_dir($root)) {
            exec('sudo -n rm -rf -- ' . escapeshellarg($root) . ' 2>/dev/null');
        }
        if (is_dir($root)) {
            $this->harness->cleanup();
        }
        $this->harness = null;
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
        $runnerEnv = getenv('SECDESK_HEALTH_CHECK_RUNNER');
        $allowSudoEnv = getenv('SECDESK_HEALTH_CHECK_ALLOW_SUDO');
        $config['update'] = [
            'channel' => 'alpha',
            'public_key_path' => $harness->root() . '/config/keys/secdesk-release.pub',
            'privileged_root' => $harness->root() . '/var/secdesk-update',
            'drain_seconds' => 2,
            'deploy_user' => $deploy,
            'runtime_user' => $runtime,
            'online_enabled' => false,
            'health_check_runner' => (is_string($runnerEnv) && $runnerEnv !== '') ? $runnerEnv : null,
            'health_check_allow_sudo' => is_string($allowSudoEnv)
                && ($allowSudoEnv === '1' || strcasecmp($allowSudoEnv, 'true') === 0),
            'health_check_php' => (static function (): ?string {
                $php = getenv('SECDESK_HEALTH_CHECK_PHP');
                return (is_string($php) && $php !== '') ? $php : null;
            })(),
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
        // Materialize real Composer vendor (no symlink) before ownership changes.
        $vendor = $harness->root() . '/vendor';
        if (is_link($vendor)) {
            $this->runAs('root', 'rm -f ' . escapeshellarg($vendor));
            $this->runAs(
                'root',
                'cp -a ' . escapeshellarg(dirname(__DIR__) . '/vendor') . ' ' . escapeshellarg($vendor)
            );
        }
        // Provisional ownership so deploy can provision; DualIdentityLayout hardens afterward.
        $this->runAs('root', 'chown -R ' . escapeshellarg($deploy) . ':' . escapeshellarg($runtime) . ' ' . escapeshellarg($harness->root()));
        $this->runAs('root', 'chmod -R u+rwX,g+rX,o-rwx ' . escapeshellarg($harness->root()));
        $this->runAs('root', 'chmod -R ug+rwX,o-rwx ' . escapeshellarg($harness->root() . '/storage'));
        $provision = $this->runAs(
            $deploy,
            'php ' . escapeshellarg($harness->root() . '/bin/update.php') . ' provision'
        );
        $this->assertSame(0, $provision['code'], $provision['output']);
        $this->assertTrue(
            DualIdentityLayout::apply($harness->root(), $deploy, $runtime),
            'Failed to apply deploy:runtime layout without world a+/0777'
        );

        $readable = $this->runAs(
            $runtime,
            'php -r ' . escapeshellarg(
                'exit(is_readable(' . var_export($priv . '/writers.lock', true) . ')&&is_readable('
                . var_export($harness->root() . '/config/config.php', true) . ')?0:2);'
            )
        );
        $this->assertSame(0, $readable['code'], 'runtime must group-read writers.lock and config: ' . $readable['output']);

        // Runtime must not modify code, config, privileged tools, or recovery state.
        $denied = [
            $harness->root() . '/app/Application.php',
            $harness->root() . '/config/config.php',
            $priv . '/tools/health-check.php',
            $priv . '/maintenance.json',
            $priv . '/.provisioned',
        ];
        foreach ($denied as $path) {
            $writeProbe = $this->runAs(
                $runtime,
                'php -r ' . escapeshellarg(
                    'exit(is_writable(' . var_export($path, true) . ')?0:1);'
                )
            );
            $this->assertSame(1, $writeProbe['code'], 'runtime must not write ' . $path);
        }
        $probe = $harness->root() . '/storage/logs/.runtime-write-probe';
        $storageWrite = $this->runAs(
            $runtime,
            'umask 007; touch ' . escapeshellarg($probe) . ' && test -w ' . escapeshellarg($probe)
            . ' || (ls -la ' . escapeshellarg($harness->root() . '/storage')
            . ' ' . escapeshellarg($harness->root() . '/storage/logs') . '; exit 1)'
        );
        $this->assertSame(0, $storageWrite['code'], 'runtime must write application storage: ' . $storageWrite['output']);

        $prepare = $this->runAs(
            $deploy,
            'php ' . escapeshellarg($harness->root() . '/bin/update.php') . ' prepare --version=0.1.0-alpha.3 --offline'
        );
        $this->assertSame(0, $prepare['code'], $prepare['output']);
        $this->assertStringContainsString('prepared', $prepare['output']);
        $prepared = json_decode($prepare['output'], true);
        $this->assertIsArray($prepared);
        $planId = (string) ($prepared['plan']['id'] ?? '');
        $this->assertNotSame('', $planId);

        // Hold exclusive drain as deploy (runner cannot open 0640 deploy:runtime lock in-process).
        $stopFile = sys_get_temp_dir() . '/secdesk-writer-stop-' . bin2hex(random_bytes(4));
        @unlink($stopFile);
        $holder = $this->startExclusiveLockHolder($deploy, $priv . '/writers.lock', $stopFile);
        try {
            $sharedBlocked = $this->runAs(
                $runtime,
                'php -r ' . escapeshellarg(
                    '$h=fopen(' . var_export($priv . '/writers.lock', true) . ',"r");'
                    . 'if($h===false){exit(2);}'
                    . 'exit(flock($h, LOCK_SH|LOCK_NB)?0:1);'
                )
            );
            $this->assertSame(1, $sharedBlocked['code'], $sharedBlocked['output']);

            // Runtime HTTP/bootstrap must fail closed while exclusive update lock is held.
            $httpBlocked = $this->runAs($runtime, $this->httpProbeCommand($harness->root()));
            $this->assertSame(1, $httpBlocked['code'], $httpBlocked['output']);
        } finally {
            $this->stopLockHolder($holder, $stopFile);
        }

        $apply = $this->runAs(
            $deploy,
            'php ' . escapeshellarg($harness->root() . '/bin/update.php') . ' apply --plan=' . escapeshellarg($planId)
        );
        $this->assertSame(0, $apply['code'], $apply['output']);
        $this->assertStringContainsString('succeeded', $apply['output']);
        // docs/ is created 0750 deploy:runtime during apply; assert as deploy (runner may lack o+x).
        $marker = $this->runAs(
            $deploy,
            'test -f ' . escapeshellarg($harness->root() . '/docs/UPDATE_MARKER.txt')
        );
        $this->assertSame(0, $marker['code'], 'UPDATE_MARKER missing after apply: ' . $apply['output']);
        $hiddenMarker = $this->runAs(
            $deploy,
            'test -f ' . escapeshellarg($harness->root() . '/resources/update/.uat-release-marker')
        );
        $this->assertSame(0, $hiddenMarker['code'], 'hidden .uat-release-marker missing after apply');

        $recoveryRoot = $priv . '/recovery';
        $recoveryMode = $this->runAs($deploy, 'stat -c %a ' . escapeshellarg($recoveryRoot));
        $this->assertSame(0, $recoveryMode['code'], $recoveryMode['output']);
        $this->assertSame('700', trim($recoveryMode['output']));
        $recoveryDenied = $this->runAs(
            $runtime,
            'php -r ' . escapeshellarg(
                'exit(is_readable(' . var_export($recoveryRoot, true) . ')?0:1);'
            )
        );
        $this->assertSame(1, $recoveryDenied['code'], 'runtime must not read recovery/: ' . $recoveryDenied['output']);

        $sharedOk = $this->runAs(
            $runtime,
            'php -r ' . escapeshellarg(
                '$h=fopen(' . var_export($priv . '/writers.lock', true) . ',"r");'
                . 'if($h===false){exit(2);}'
                . 'exit(flock($h, LOCK_SH|LOCK_NB)?0:1);'
            )
        );
        $this->assertSame(0, $sharedOk['code'], $sharedOk['output']);

        $httpOk = $this->runAs($runtime, $this->httpProbeCommand($harness->root()));
        $this->assertSame(0, $httpOk['code'], $httpOk['output']);

        // Capture public ACL (Caddy-like) before rollback when available.
        $indexAclBefore = '';
        $aclProbe = $this->runAs($deploy, 'getfacl -p ' . escapeshellarg($harness->root() . '/public/index.php') . ' 2>/dev/null || true');
        if ($aclProbe['code'] === 0) {
            $indexAclBefore = $aclProbe['output'];
        }

        // Damage front-controller as a naive zip extract with umask 0027 would (deploy:deploy 0640).
        $this->runAs(
            'root',
            'chown ' . escapeshellarg($deploy) . ':' . escapeshellarg($deploy) . ' '
            . escapeshellarg($harness->root() . '/public/index.php')
            . ' && chmod 0600 ' . escapeshellarg($harness->root() . '/public/index.php')
        );

        $rollback = $this->runAs(
            $deploy,
            'php ' . escapeshellarg($harness->root() . '/bin/update.php') . ' rollback --confirm'
        );
        $this->assertSame(0, $rollback['code'], $rollback['output']);
        $this->assertStringContainsString('rolled_back', $rollback['output']);

        $mirror = $this->runAs(
            $deploy,
            'php -r ' . escapeshellarg(
                '$j=json_decode(file_get_contents('
                . var_export($harness->root() . '/storage/updates/status.json', true)
                . '),true); echo $j["phase"]??"";'
            )
        );
        $this->assertSame(0, $mirror['code'], $mirror['output']);
        $this->assertSame('rolled_back', trim($mirror['output']));

        $indexMode = $this->runAs(
            $deploy,
            'stat -c %a:%G ' . escapeshellarg($harness->root() . '/public/index.php')
        );
        $this->assertSame(0, $indexMode['code'], $indexMode['output']);
        $this->assertMatchesRegularExpression('/^640:/', trim($indexMode['output']));
        $this->assertStringContainsString(':' . $runtime, trim($indexMode['output']));

        $runtimeRead = $this->runAs(
            $runtime,
            'php -r ' . escapeshellarg(
                'exit(is_readable(' . var_export($harness->root() . '/public/index.php', true) . ')?0:1);'
            )
        );
        $this->assertSame(0, $runtimeRead['code'], 'runtime must read public/index.php after rollback');

        $runtimeWriteDenied = $this->runAs(
            $runtime,
            'php -r ' . escapeshellarg(
                'exit(is_writable(' . var_export($harness->root() . '/public/index.php', true) . ')?0:1);'
            )
        );
        $this->assertSame(1, $runtimeWriteDenied['code'], 'runtime must not write public/index.php');

        $dbWrite = $this->runAs(
            $runtime,
            'php -r ' . escapeshellarg(
                'exit(is_writable(' . var_export($harness->root() . '/storage/database/app.sqlite', true) . ')?0:1);'
            )
        );
        $this->assertSame(0, $dbWrite['code'], 'runtime must write sqlite after rollback: ' . $dbWrite['output']);

        $httpAfter = $this->runAs($runtime, $this->httpProbeCommand($harness->root()));
        $this->assertSame(0, $httpAfter['code'], 'front-controller under runtime after rollback: ' . $httpAfter['output']);

        $hiddenGone = $this->runAs(
            $deploy,
            'test ! -e ' . escapeshellarg($harness->root() . '/resources/update/.uat-release-marker')
        );
        $this->assertSame(0, $hiddenGone['code'], 'hidden release marker must be removed on rollback');
        $toolsKept = $this->runAs(
            $deploy,
            'test -f ' . escapeshellarg($harness->root() . '/resources/update/recovery-engine.php')
            . ' && test -f ' . escapeshellarg($harness->root() . '/resources/update/health-check.php')
        );
        $this->assertSame(0, $toolsKept['code'], 'protected update tools must survive rollback');

        if ($indexAclBefore !== '' && str_contains($indexAclBefore, 'user:')) {
            $aclAfter = $this->runAs($deploy, 'getfacl -p ' . escapeshellarg($harness->root() . '/public/index.php') . ' 2>/dev/null || true');
            $this->assertSame(0, $aclAfter['code']);
            // Named ACL entries captured at backup must survive rollback when present.
            if (preg_match('/^user:[^:]+:/m', $indexAclBefore) === 1) {
                $this->assertMatchesRegularExpression('/^user:[^:]+:/m', $aclAfter['output']);
            }
        }
    }

    /**
     * @return array{proc:resource,pipes:array<int,resource>}
     */
    private function startExclusiveLockHolder(string $user, string $lockPath, string $stopFile): array
    {
        $php = 'php -r ' . escapeshellarg(
            '$h=fopen(' . var_export($lockPath, true) . ',"r+");'
            . 'if($h===false){fwrite(STDERR,"open failed"); exit(2);}'
            . 'if(!flock($h, LOCK_EX)){fwrite(STDERR,"flock failed"); exit(3);}'
            . 'fwrite(STDOUT,"held\n"); fflush(STDOUT);'
            . '$stop=' . var_export($stopFile, true) . ';'
            . 'for($i=0;$i<120;$i++){if(is_file($stop)){exit(0);} usleep(200000);}'
        );
        $cmd = 'sudo -n -u ' . escapeshellarg($user) . ' -- ' . $php;
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $descriptors, $pipes);
        $this->assertIsResource($proc);
        stream_set_blocking($pipes[1], true);
        $line = fgets($pipes[1]);
        $this->assertIsString($line);
        $this->assertStringContainsString('held', $line);
        return ['proc' => $proc, 'pipes' => $pipes];
    }

    /**
     * @param array{proc:resource,pipes:array<int,resource>} $holder
     */
    private function stopLockHolder(array $holder, string $stopFile): void
    {
        file_put_contents($stopFile, "1\n");
        $deadline = time() + 5;
        do {
            $status = proc_get_status($holder['proc']);
            if (empty($status['running'])) {
                break;
            }
            usleep(100000);
        } while (time() <= $deadline);
        foreach ($holder['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $status = proc_get_status($holder['proc']);
        if (!empty($status['running'])) {
            proc_terminate($holder['proc'], 9);
        }
        proc_close($holder['proc']);
        @unlink($stopFile);
    }

    private function httpProbeCommand(string $root): string
    {
        // Exercise Application::handle as the runtime identity (session/bootstrap path).
        return 'php -r ' . escapeshellarg(
            'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . '$_SERVER["REQUEST_METHOD"]="GET";'
            . '$_SERVER["REQUEST_URI"]="/login";'
            . '$_SERVER["SCRIPT_NAME"]="/index.php";'
            . '$_SERVER["REMOTE_ADDR"]="127.0.0.1";'
            . '$app=new SecDesk\\Application(' . var_export($root, true) . ');'
            . 'try {'
            . '$res=$app->handle(SecDesk\\Http\\Request::fromGlobals());'
            . '$code=$res->status();'
            . 'fwrite(STDOUT, "http=".$code);'
            . 'exit($code>=400?1:0);'
            . '} catch (Throwable $e) {'
            . 'fwrite(STDERR, $e->getMessage());'
            . 'exit(1);'
            . '}'
        );
    }

    /**
     * @return array{code:int,output:string}
     */
    private function runAs(string $user, string $command): array
    {
        $full = 'sudo -n -u ' . escapeshellarg($user) . ' -- bash -lc ' . escapeshellarg($command) . ' 2>&1';
        $out = [];
        $code = 0;
        exec($full, $out, $code);
        return [
            'code' => $code,
            'output' => implode("\n", $out),
        ];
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
