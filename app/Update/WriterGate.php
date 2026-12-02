<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Shared/exclusive gate so updates can drain in-flight application writers.
 *
 * Application mutating paths should acquire a shared lock (non-blocking prefer).
 * The updater acquires an exclusive lock after enabling maintenance.
 */
final class WriterGate
{
    /** @var resource|null */
    private $handle = null;

    private bool $exclusive = false;

    public function __construct(
        private readonly string $lockPath,
    ) {
    }

    public function acquireShared(int $timeoutSeconds = 5): void
    {
        $this->open();
        $deadline = time() + max(0, $timeoutSeconds);
        do {
            if (flock($this->handle, LOCK_SH | LOCK_NB)) {
                $this->exclusive = false;
                return;
            }
            usleep(100000);
        } while (time() <= $deadline);
        throw new RuntimeException('Unable to acquire shared application writer lock.');
    }

    public function acquireExclusive(int $drainSeconds = 15): void
    {
        $this->open();
        $deadline = time() + max(1, $drainSeconds);
        do {
            if (flock($this->handle, LOCK_EX | LOCK_NB)) {
                $this->exclusive = true;
                return;
            }
            usleep(200000);
        } while (time() <= $deadline);
        throw new RuntimeException('Timed out draining application writers for exclusive update lock.');
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
        $this->exclusive = false;
    }

    public function isExclusive(): bool
    {
        return $this->exclusive;
    }

    /** @return resource */
    private function open()
    {
        if ($this->handle !== null) {
            return $this->handle;
        }
        $dir = dirname($this->lockPath);
        PathGuard::assertSafeDirectory($dir, true, 0750);
        if (!is_file($this->lockPath)) {
            touch($this->lockPath);
            chmod($this->lockPath, 0640);
        }
        if (is_link($this->lockPath)) {
            throw new RuntimeException('Writer lock path must not be a symlink.');
        }
        $handle = fopen($this->lockPath, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Unable to open writer gate lock.');
        }
        $this->handle = $handle;
        return $handle;
    }

    public function __destruct()
    {
        $this->release();
    }
}
