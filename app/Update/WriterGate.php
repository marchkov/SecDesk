<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Shared/exclusive gate for draining in-flight requests (including GET/session writers).
 *
 * The lock file must be pre-provisioned by the deploy identity with a stable inode and
 * mode that allows the runtime (PHP-FPM) identity to open it read-only for LOCK_SH.
 * Runtime must never create or truncate this file.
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

    /**
     * Deploy-only: create writers.lock with group-readable mode for the runtime group.
     */
    public static function provision(string $lockPath, int $mode = 0640): void
    {
        $dir = dirname($lockPath);
        PathGuard::assertSafeDirectory($dir, true, 0750);
        if (is_link($lockPath)) {
            throw new RuntimeException('Writer lock must not be a symlink.');
        }
        if (!is_file($lockPath)) {
            $tmp = $lockPath . '.provision-' . bin2hex(random_bytes(8));
            if (file_put_contents($tmp, "secdesk-writers-lock\n") === false || !rename($tmp, $lockPath)) {
                @unlink($tmp);
                throw new RuntimeException('Unable to provision writer lock.');
            }
        }
        chmod($lockPath, $mode);
        // Keep a stable inode: never unlink/recreate during normal operation.
    }

    public function acquireShared(int $timeoutSeconds = 5): void
    {
        $handle = $this->openShared();
        $deadline = time() + max(0, $timeoutSeconds);
        do {
            if (flock($handle, LOCK_SH | LOCK_NB)) {
                $this->exclusive = false;
                return;
            }
            usleep(100000);
        } while (time() <= $deadline);
        throw new RuntimeException('Unable to acquire shared application writer lock.');
    }

    public function acquireExclusive(int $drainSeconds = 15): void
    {
        $handle = $this->openExclusive();
        $deadline = time() + max(1, $drainSeconds);
        do {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $this->exclusive = true;
                return;
            }
            usleep(200000);
        } while (time() <= $deadline);
        throw new RuntimeException('Timed out draining application writers for exclusive update lock.');
    }

    /**
     * Reuse an already-held exclusive gate (automatic rollback under apply).
     */
    public static function fromHeldExclusive(self $held): self
    {
        if (!$held->isExclusive() || $held->handle === null) {
            throw new RuntimeException('Cannot wrap an unheld exclusive writer gate.');
        }
        $wrapper = new self($held->lockPath);
        $wrapper->handle = $held->handle;
        $wrapper->exclusive = true;
        // Wrapper does not own/close the handle.
        $wrapper->ownsHandle = false;
        return $wrapper;
    }

    private bool $ownsHandle = true;

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        if ($this->ownsHandle) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
        }
        $this->handle = null;
        $this->exclusive = false;
        $this->ownsHandle = true;
    }

    public function isExclusive(): bool
    {
        return $this->exclusive;
    }

    public function isHeld(): bool
    {
        return $this->handle !== null;
    }

    /** @return resource */
    private function openShared()
    {
        if ($this->handle !== null) {
            return $this->handle;
        }
        if (!is_file($this->lockPath) || is_link($this->lockPath)) {
            throw new RuntimeException(
                'Writer lock is not provisioned. Deploy must run: php bin/update.php provision'
            );
        }
        PathGuard::assertNoSymlinkAncestors($this->lockPath);
        // Read-only open so PHP-FPM never needs write permission on the privileged lock.
        $handle = fopen($this->lockPath, 'r');
        if ($handle === false) {
            throw new RuntimeException(
                'Unable to open writer lock for shared access (check group readability for runtime user).'
            );
        }
        $this->handle = $handle;
        $this->ownsHandle = true;
        return $handle;
    }

    /** @return resource */
    private function openExclusive()
    {
        if ($this->handle !== null) {
            return $this->handle;
        }
        if (!is_file($this->lockPath) || is_link($this->lockPath)) {
            throw new RuntimeException('Writer lock is not provisioned for exclusive drain.');
        }
        PathGuard::assertNoSymlinkAncestors($this->lockPath);
        $handle = fopen($this->lockPath, 'r+');
        if ($handle === false) {
            throw new RuntimeException('Unable to open writer lock exclusively (deploy identity required).');
        }
        $this->handle = $handle;
        $this->ownsHandle = true;
        return $handle;
    }

    public function __destruct()
    {
        $this->release();
    }
}
