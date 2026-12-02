<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Durable privileged recovery journal covering every mutation phase.
 * Web-writable JSON is never treated as authoritative.
 */
final class RecoveryJournal
{
    public const PHASE_IDLE = 'idle';
    public const PHASE_PREPARED = 'prepared';
    public const PHASE_DRAINING = 'draining';
    public const PHASE_BACKUP = 'backup';
    public const PHASE_FAILED_BEFORE_BACKUP = 'failed_before_backup';
    public const PHASE_APPLYING = 'applying';
    public const PHASE_MIGRATING = 'migrating';
    public const PHASE_HEALTH = 'health';
    public const PHASE_COMMITTING = 'committing';
    public const PHASE_SUCCEEDED = 'succeeded';
    public const PHASE_FAILED_NEEDS_ROLLBACK = 'failed_needs_rollback';
    public const PHASE_ROLLING_BACK = 'rolling_back';
    public const PHASE_ROLLED_BACK = 'rolled_back';
    public const PHASE_MANUAL_RECOVERY = 'manual_recovery';

    /** @var list<string> */
    private const MUTATING = [
        self::PHASE_DRAINING,
        self::PHASE_BACKUP,
        self::PHASE_FAILED_BEFORE_BACKUP,
        self::PHASE_APPLYING,
        self::PHASE_MIGRATING,
        self::PHASE_HEALTH,
        self::PHASE_COMMITTING,
        self::PHASE_FAILED_NEEDS_ROLLBACK,
        self::PHASE_ROLLING_BACK,
        self::PHASE_MANUAL_RECOVERY,
    ];

    /** Phases that require restore from a recovery point. */
    public function needsRestore(): bool
    {
        return in_array($this->phase(), [
            self::PHASE_APPLYING,
            self::PHASE_MIGRATING,
            self::PHASE_HEALTH,
            self::PHASE_FAILED_NEEDS_ROLLBACK,
            self::PHASE_ROLLING_BACK,
            self::PHASE_MANUAL_RECOVERY,
        ], true);
    }

    public function __construct(
        private readonly string $journalPath,
        private readonly ?string $webStatusMirrorPath = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        if (!is_file($this->journalPath)) {
            return ['phase' => self::PHASE_IDLE];
        }
        if (is_link($this->journalPath)) {
            throw new RuntimeException('Recovery journal must not be a symlink.');
        }
        $raw = file_get_contents($this->journalPath);
        if (!is_string($raw) || $raw === '') {
            return ['phase' => self::PHASE_IDLE];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException('Recovery journal is corrupt.');
        }
        if (!isset($data['phase']) || !is_string($data['phase'])) {
            $data['phase'] = self::PHASE_IDLE;
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $state
     */
    public function write(array $state): void
    {
        $state['updated_at'] = gmdate('c');
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to encode recovery journal.');
        }
        PathGuard::writeFileVerified($this->journalPath, $json . "\n");
        chmod($this->journalPath, 0640);
        $this->mirrorWebStatus($state);
    }

    /**
     * Merge fields into the current journal while preserving recovery identifiers.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function update(array $fields): array
    {
        $current = $this->read();
        foreach ($fields as $key => $value) {
            $current[$key] = $value;
        }
        // Never drop recovery coordinates once recorded unless explicitly cleared.
        if (!array_key_exists('recovery_id', $fields) && isset($current['recovery_id'])) {
            $fields['recovery_id'] = $current['recovery_id'];
        }
        if (!array_key_exists('recovery_path', $fields) && isset($current['recovery_path'])) {
            $fields['recovery_path'] = $current['recovery_path'];
        }
        $this->write($current);
        return $current;
    }

    public function phase(): string
    {
        return (string) ($this->read()['phase'] ?? self::PHASE_IDLE);
    }

    public function needsRecovery(): bool
    {
        return in_array($this->phase(), self::MUTATING, true);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function mirrorWebStatus(array $state): void
    {
        if ($this->webStatusMirrorPath === null) {
            return;
        }
        $plan = is_array($state['plan'] ?? null) ? $state['plan'] : null;
        $mirror = [
            'phase' => $state['phase'] ?? self::PHASE_IDLE,
            'plan_id' => $plan['id'] ?? ($state['plan_id'] ?? null),
            'from_version' => $state['from_version'] ?? null,
            'target_version' => $state['target_version'] ?? null,
            'recovery_id' => $state['recovery_id'] ?? null,
            'updated_at' => $state['updated_at'] ?? gmdate('c'),
            'result' => $state['result'] ?? null,
            'error' => isset($state['error']) ? (string) $state['error'] : null,
            // Plan paths intentionally omitted — Admin uses plan_id; CLI re-opens trusted copies.
            'plan' => $plan !== null ? [
                'id' => $plan['id'] ?? null,
                'version' => $plan['version'] ?? null,
                'channel' => $plan['channel'] ?? null,
                'source' => $plan['source'] ?? null,
                'package_sha256' => $plan['package_sha256'] ?? null,
                'schema_version' => $plan['schema_version'] ?? null,
                'status' => $plan['status'] ?? null,
                'created_at' => $plan['created_at'] ?? null,
                'inbox_package' => $plan['inbox_package'] ?? null,
                'inbox_manifest' => $plan['inbox_manifest'] ?? null,
                'inbox_signature' => $plan['inbox_signature'] ?? null,
            ] : null,
            'authoritative' => false,
            'note' => 'Web status mirror only. Privileged journal is authoritative.',
        ];
        $json = json_encode($mirror, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            return;
        }
        try {
            PathGuard::writeFileVerified($this->webStatusMirrorPath, $json . "\n");
            chmod($this->webStatusMirrorPath, 0640);
        } catch (\Throwable) {
            // Mirror failure must not block privileged journal writes.
        }
    }
}
