<?php

declare(strict_types=1);

namespace SecDesk\Services\Import;

use SecDesk\Update\MaintenanceGate;
use SecDesk\Update\PrivilegedWorkspace;
use SecDesk\Update\WriterGate;

/**
 * Import commits are ordinary application writes. When the updater is provisioned,
 * they take the shared writer lock so an exclusive apply drains them, and they
 * refuse to run while authoritative maintenance is on.
 */
final class ImportWriteGuard
{
    private ?WriterGate $gate = null;

    public function acquire(string $projectRoot): void
    {
        $privileged = MaintenanceGate::resolvePrivilegedRoot($projectRoot);
        if (!PrivilegedWorkspace::isProvisioned($privileged)) {
            return;
        }
        $state = MaintenanceGate::inspect($projectRoot);
        if ($state['enabled']) {
            throw new ImportException('maintenance', 'Imports are paused while maintenance is enabled.');
        }
        $gate = new WriterGate($privileged . '/writers.lock');
        try {
            $gate->acquireShared(5);
        } catch (\RuntimeException) {
            throw new ImportException('locked', 'An update holds the application writer lock.');
        }
        $this->gate = $gate;
    }

    public function release(): void
    {
        $this->gate?->release();
        $this->gate = null;
    }
}
