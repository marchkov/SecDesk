<?php

declare(strict_types=1);

namespace SecDesk\Update;

/**
 * Compatibility wrapper: privileged RecoveryJournal is authoritative.
 * Web-only callers should prefer reading the status mirror via readWebMirror().
 */
final class UpdateStateStore
{
    private readonly RecoveryJournal $journal;

    public function __construct(
        private readonly string $journalPath,
        private readonly ?string $webStatusPath = null,
    ) {
        $this->journal = new RecoveryJournal($this->journalPath, $this->webStatusPath);
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        return $this->journal->read();
    }

    /**
     * @param array<string, mixed> $state
     */
    public function write(array $state): void
    {
        $this->journal->write($state);
    }

    public function clear(): void
    {
        if (is_file($this->journalPath) && !is_link($this->journalPath)) {
            @unlink($this->journalPath);
        }
    }

    public function journal(): RecoveryJournal
    {
        return $this->journal;
    }

    /**
     * @return array<string, mixed>
     */
    public function readWebMirror(): array
    {
        if ($this->webStatusPath === null || !is_file($this->webStatusPath)) {
            return [];
        }
        $raw = file_get_contents($this->webStatusPath);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }
}
