<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;
use SecDesk\Repositories\UpdateRepository;

/**
 * Privileged rollback/recover delegates to the independently installed recovery engine.
 */
final class RollbackService
{
    public function __construct(
        private readonly UpdatePaths $paths,
        private readonly MaintenanceService $maintenance,
        private readonly UpdateStateStore $state,
        private readonly ?UpdateRepository $repository = null,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function rollback(
        array $config,
        bool $warnSubsequentChanges = true,
        bool $confirmDestructive = false,
        ?UpdateLock $heldLock = null,
        ?WriterGate $heldWriterGate = null,
    ): array {
        // Side-effect free confirmation check BEFORE any lock/maintenance/journal mutation.
        $state = $this->state->journal()->read();
        $phase = (string) ($state['phase'] ?? '');
        if (
            $warnSubsequentChanges
            && in_array($phase, [
                RecoveryJournal::PHASE_SUCCEEDED,
                RecoveryJournal::PHASE_IDLE,
                RecoveryJournal::PHASE_PREPARED,
                RecoveryJournal::PHASE_ROLLED_BACK,
            ], true)
            && !$confirmDestructive
        ) {
            throw new RuntimeException(
                'Manual rollback after a successful update requires --confirm to acknowledge possible loss of later database changes.'
            );
        }
        $driver = (string) ($config['database']['driver'] ?? 'sqlite');
        if ($driver === 'mariadb') {
            $allow = getenv('SECDESK_ALLOW_MARIADB_UPDATE');
            if (!is_string($allow) || ($allow !== '1' && strcasecmp($allow, 'true') !== 0)) {
                throw new RuntimeException(
                    'MariaDB apply/rollback is disabled until verified on a disposable host. '
                    . 'Use SQLite for updater UAT, or set SECDESK_ALLOW_MARIADB_UPDATE=1 to override.'
                );
            }
        }
        (new HealthCheckService($this->paths->root(), $this->paths->privilegedRoot(), $config))
            ->assertReady($config);

        $lock = null;
        $ownsLock = false;
        $writerGate = $heldWriterGate;
        $ownsWriters = false;
        $locksHeld = $heldLock !== null && $heldWriterGate !== null && $heldWriterGate->isExclusive();

        if (!$locksHeld) {
            $lock = new UpdateLock($this->paths->lockPath());
            $lock->acquire();
            $ownsLock = true;
            $this->maintenance->enable('SecDesk rollback in progress', 'rollback');
            $writerGate = new WriterGate($this->paths->writersLockPath());
            $writerGate->acquireExclusive((int) ($config['update']['drain_seconds'] ?? 15));
            $ownsWriters = true;
            $locksHeld = true;
        } else {
            $lock = UpdateLock::fromHeld($heldLock);
        }

        try {
            $engine = $this->paths->toolsRoot() . '/recovery-engine.php';
            $this->assertEngineSafe($engine);
            $result = $this->invokeEngine($engine, 'rollback', $config, true, $locksHeld);
            try {
                $this->repository?->record(
                    (string) ($state['target_version'] ?? ''),
                    (string) ($result['restored_version'] ?? ''),
                    'rollback',
                    'rolled_back',
                    (string) ($result['recovery_id'] ?? ''),
                    ['engine' => 'recovery-engine.php']
                );
            } catch (\Throwable) {
            }
            return $result;
        } finally {
            if ($ownsWriters && $writerGate !== null) {
                $writerGate->release();
            }
            if ($ownsLock) {
                $lock->release();
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function recover(array $config, ?UpdateLock $heldLock = null, ?WriterGate $heldWriterGate = null): array
    {
        return $this->rollback(
            $config,
            warnSubsequentChanges: false,
            confirmDestructive: true,
            heldLock: $heldLock,
            heldWriterGate: $heldWriterGate
        );
        // Note: crash windows that need clear-pre-mutation are handled by invokeEngine('recover').
    }

    /**
     * Deterministic journal crash-window recovery (may no-op or clear pre-mutation phases).
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function recoverJournal(array $config, ?UpdateLock $heldLock = null, ?WriterGate $heldWriterGate = null): array
    {
        $lock = $heldLock !== null ? UpdateLock::fromHeld($heldLock) : new UpdateLock($this->paths->lockPath());
        $ownsLock = $heldLock === null;
        if ($ownsLock) {
            $lock->acquire();
        }
        $writerGate = $heldWriterGate;
        $ownsWriters = false;
        if ($writerGate === null) {
            $phase = $this->state->journal()->phase();
            if ($this->state->journal()->needsRecovery()) {
                $this->maintenance->enable('SecDesk recovery in progress', 'recover');
                $writerGate = new WriterGate($this->paths->writersLockPath());
                $writerGate->acquireExclusive((int) ($config['update']['drain_seconds'] ?? 15));
                $ownsWriters = true;
            }
        }
        try {
            $engine = $this->paths->toolsRoot() . '/recovery-engine.php';
            $this->assertEngineSafe($engine);
            $locksHeld = ($heldLock !== null && $heldWriterGate !== null && $heldWriterGate->isExclusive())
                || ($ownsWriters && $ownsLock);
            return $this->invokeEngine($engine, 'recover', $config, false, $locksHeld);
        } finally {
            if ($ownsWriters && $writerGate !== null) {
                $writerGate->release();
            }
            if ($ownsLock) {
                $lock->release();
            }
        }
    }

    private function assertEngineSafe(string $engine): void
    {
        $posix = str_replace('\\', '/', $engine);
        if (str_contains($posix, '/storage/') || !is_file($engine) || is_link($engine)) {
            throw new RuntimeException('Privileged recovery engine missing or unsafe. Run: php bin/update.php provision');
        }
        PathGuard::assertNoSymlinkAncestors($engine);
        $realEngine = realpath($engine);
        $realTools = realpath($this->paths->toolsRoot());
        if ($realEngine === false || $realTools === false || !str_starts_with($realEngine, $realTools)) {
            throw new RuntimeException('Recovery engine escapes privileged tools directory.');
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function invokeEngine(
        string $engine,
        string $command,
        array $config,
        bool $requireConfirm,
        bool $locksHeld,
    ): array {
        $args = [
            PHP_BINARY,
            $engine,
            '--root=' . $this->paths->root(),
            '--privileged-root=' . $this->paths->privilegedRoot(),
            '--drain-seconds=' . (string) ((int) ($config['update']['drain_seconds'] ?? 15)),
            $command,
        ];
        if ($requireConfirm) {
            $args[] = '--confirm';
        }
        if ($locksHeld) {
            $args[] = '--locks-held';
        }
        $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($args, $descriptor, $pipes, $this->paths->root());
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start privileged recovery engine.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0) {
            throw new RuntimeException('Recovery engine failed: ' . trim($stderr !== '' ? $stderr : $stdout));
        }
        $decoded = json_decode(trim($stdout), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Recovery engine returned invalid JSON.');
        }
        return $decoded;
    }
}
