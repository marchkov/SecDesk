<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Exclusive flock-based update lock.
 */
final class UpdateLock
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(
        private readonly string $lockPath,
    ) {
    }

    public function acquire(): void
    {
        if ($this->handle !== null) {
            return;
        }
        $dir = dirname($this->lockPath);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create update lock directory.');
        }
        if (!is_file($this->lockPath)) {
            touch($this->lockPath);
            chmod($this->lockPath, 0640);
        }
        $handle = fopen($this->lockPath, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Unable to open update lock.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException('Another update is already in progress.');
        }
        ftruncate($handle, 0);
        fwrite($handle, (string) getmypid() . ' ' . gmdate('c'));
        fflush($handle);
        $this->handle = $handle;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
