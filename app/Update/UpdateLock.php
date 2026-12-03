<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Exclusive flock-based update lock (one lock across apply and automatic rollback).
 */
final class UpdateLock
{
    /** @var resource|null */
    private $handle = null;

    private bool $ownsHandle = false;

    public function __construct(
        private readonly string $lockPath,
    ) {
    }

    /**
     * Wrap an already-held lock so nested services do not re-acquire.
     */
    public static function fromHeld(self $held): self
    {
        if (!$held->isHeld()) {
            throw new RuntimeException('Cannot wrap an unheld update lock.');
        }
        $wrapper = new self($held->lockPath);
        $wrapper->handle = $held->handle;
        $wrapper->ownsHandle = false;
        return $wrapper;
    }

    public function isHeld(): bool
    {
        return $this->handle !== null;
    }

    public function acquire(): void
    {
        if ($this->handle !== null) {
            return;
        }
        $dir = dirname($this->lockPath);
        PathGuard::assertSafeDirectory($dir, true, 0750);
        if (!is_file($this->lockPath)) {
            touch($this->lockPath);
            chmod($this->lockPath, 0640);
        }
        if (is_link($this->lockPath)) {
            throw new RuntimeException('Update lock path must not be a symlink.');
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
        $this->ownsHandle = true;
    }

    public function release(): void
    {
        if ($this->handle === null || !$this->ownsHandle) {
            $this->handle = null;
            $this->ownsHandle = false;
            return;
        }
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
        $this->ownsHandle = false;
    }

    public function __destruct()
    {
        $this->release();
    }
}
