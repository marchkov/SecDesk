<?php

declare(strict_types=1);

namespace SecDesk\Services\Import;

use PDO;
use PDOException;
use SecDesk\Integrations\Nessus\NessusCsvParser;
use SecDesk\Integrations\Nessus\NetworkLabel;
use SecDesk\Repositories\AuditRepository;
use SecDesk\Support\AppTime;
use SecDesk\Support\Clock;

/**
 * Preview files stay outside public/. Accept re-reads those bytes and commits one transaction per file.
 */
final class NessusImportService
{
    public function __construct(
        private readonly string $projectRoot,
        private readonly PDO $pdo,
        private readonly ImportLimits $limits,
        private readonly CanonicalImporter $importer = new CanonicalImporter(),
        private readonly NessusCsvParser $parser = new NessusCsvParser(),
        private readonly ?AuditRepository $audit = null,
    ) {
    }

    /**
     * @param list<array{tmp_name:string,name:string,error:int,size:int}> $uploads
     */
    public function stage(int $userId, array $uploads, ?string $ip, int $declaredCount = 0): string
    {
        $this->purgeExpired();
        $received = count($uploads);
        $selection = UploadSelection::partition($uploads);
        $uploads = $selection['accepted'];
        if ($uploads === []) {
            throw new ImportException('bad_csv', 'Only .csv files can be imported.');
        }
        $selected = max($declaredCount, count($uploads));
        if ($declaredCount > $received || $selected > $this->limits->maxFiles) {
            throw new ImportException(
                'limit_files',
                'Selected ' . $selected . ' files. Maximum allowed: ' . $this->limits->maxFiles . '.'
            );
        }
        $token = bin2hex(random_bytes(16));
        $dir = $this->previewDirectory($token);
        if (!mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new ImportException('bad_csv', 'Unable to store the preview.');
        }
        $now = Clock::nowUtcString();
        $expires = Clock::nowUtc()->modify('+' . $this->limits->previewTtlSeconds . ' seconds')->format('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO import_previews (user_id, token, status, created_at, expires_at)
             VALUES (:user_id, :token, \'open\', :created_at, :expires_at)'
        )->execute([
            'user_id' => $userId,
            'token' => $token,
            'created_at' => $now,
            'expires_at' => $expires,
        ]);
        $previewId = (int) $this->pdo->lastInsertId();
        $hashes = [];
        try {
            foreach ($uploads as $upload) {
                $stored = $this->storeUpload($dir, $upload);
                $summary = $this->parser->summarize($stored['path'], $this->limits, $stored['display']);
                $conflicts = $this->importer->conflictsFor($this->pdo, $summary['hosts'], $summary['networks']);
                $summary['conflicts'] = array_slice($conflicts, 0, 50);
                $summary['conflict_count'] = count($conflicts);
                unset($summary['hosts']);
                $json = json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!is_string($json)) {
                    throw new ImportException('bad_csv', 'Unable to store the preview summary.');
                }
                $this->pdo->prepare(
                    'INSERT INTO import_preview_files (
                        preview_id, stored_name, original_filename, byte_size, content_sha256, summary_json
                     ) VALUES (
                        :preview_id, :stored_name, :original_filename, :byte_size, :content_sha256, :summary_json
                     )'
                )->execute([
                    'preview_id' => $previewId,
                    'stored_name' => $stored['name'],
                    'original_filename' => $stored['display'],
                    'byte_size' => $stored['size'],
                    'content_sha256' => $stored['sha256'],
                    'summary_json' => $json,
                ]);
                $hashes[] = $stored['sha256'];
            }
        } catch (\Throwable $e) {
            $this->deleteTree($dir);
            $this->pdo->prepare('DELETE FROM import_preview_files WHERE preview_id = :id')->execute(['id' => $previewId]);
            $this->pdo->prepare('DELETE FROM import_previews WHERE id = :id')->execute(['id' => $previewId]);
            throw $e;
        }
        $this->audit?->write($userId, 'import.preview', 'import_preview', (string) $previewId, $ip, [
            'files' => count($hashes),
            'sha256' => $hashes,
        ]);
        return $token;
    }

    /**
     * @return array{preview:array<string,mixed>,files:list<array<string,mixed>>}
     */
    public function previewFor(int $userId, string $token): array
    {
        $this->purgeExpired();
        $preview = $this->requirePreview($userId, $token);
        $files = $this->previewFiles((int) $preview['id']);
        foreach ($files as &$file) {
            $decoded = json_decode((string) $file['summary_json'], true);
            $file['summary'] = is_array($decoded) ? $decoded : [];
        }
        unset($file);
        return ['preview' => $preview, 'files' => $files];
    }

    /**
     * @param array<string,mixed> $input posted options, revalidated here
     * @return array{batch_id:int,status:string,files:list<array<string,mixed>>,retryable:bool}
     */
    public function accept(int $userId, string $token, array $input, ?string $ip): array
    {
        $loaded = $this->previewFor($userId, $token);
        $preview = $loaded['preview'];
        if (($preview['status'] ?? '') !== 'open') {
            throw new ImportException('expired', 'This preview is no longer open.');
        }
        $retain = !isset($input['retain_original']) || (string) $input['retain_original'] !== '0';
        $guard = new ImportWriteGuard();
        $guard->acquire($this->projectRoot);
        $now = Clock::nowUtcString();
        $this->pdo->prepare(
            'INSERT INTO import_batches (user_id, status, created_at, finished_at) VALUES (:user_id, \'processing\', :created_at, NULL)'
        )->execute(['user_id' => $userId, 'created_at' => $now]);
        $batchId = (int) $this->pdo->lastInsertId();
        $results = [];
        $ok = 0;
        $duplicates = 0;
        $failed = 0;
        $retryable = false;
        $status = 'failed';
        try {
            foreach ($loaded['files'] as $file) {
                $result = $this->acceptOne($batchId, $file, $input, $retain, $userId);
                $results[] = $result;
                if ($result['status'] === 'completed') {
                    $ok++;
                } elseif ($result['status'] === 'duplicate') {
                    $duplicates++;
                } else {
                    $failed++;
                    $code = (string) ($result['error_code'] ?? '');
                    if (in_array($code, ['missing_time', 'conflict', 'invalid_time', 'ambiguous_time'], true)) {
                        $retryable = true;
                    }
                }
            }
            if ($failed > 0 && $ok > 0) {
                $status = 'partial';
            } elseif ($failed > 0) {
                $status = 'failed';
            } elseif ($duplicates > 0 && $ok > 0) {
                $status = 'completed_with_skips';
            } elseif ($duplicates > 0) {
                $status = 'skipped';
            } else {
                $status = 'completed';
            }
            $this->pdo->prepare('UPDATE import_batches SET status = :status, finished_at = :finished_at WHERE id = :id')
                ->execute(['status' => $status, 'finished_at' => Clock::nowUtcString(), 'id' => $batchId]);
            if (!$retryable) {
                $this->pdo->prepare('UPDATE import_previews SET status = \'consumed\' WHERE id = :id')
                    ->execute(['id' => (int) $preview['id']]);
                $this->deleteTree($this->previewDirectory($token));
            }
        } finally {
            $guard->release();
        }
        $this->audit?->write($userId, 'import.accept', 'import_batch', (string) $batchId, $ip, [
            'status' => $status,
            'completed' => $ok,
            'duplicates' => $duplicates,
            'failed' => $failed,
        ]);
        return ['batch_id' => $batchId, 'status' => $status, 'files' => $results, 'retryable' => $retryable];
    }

    public function purgeExpired(): void
    {
        $now = Clock::nowUtcString();
        $statement = $this->pdo->prepare(
            'SELECT id, token FROM import_previews WHERE status = \'open\' AND expires_at < :now'
        );
        $statement->execute(['now' => $now]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $token = (string) $row['token'];
            if (preg_match('/^[a-f0-9]{32}$/', $token) === 1) {
                $this->deleteTree($this->previewDirectory($token));
            }
            $this->pdo->prepare('DELETE FROM import_preview_files WHERE preview_id = :id')->execute(['id' => (int) $row['id']]);
            $this->pdo->prepare('UPDATE import_previews SET status = \'expired\' WHERE id = :id')->execute(['id' => (int) $row['id']]);
        }
    }

    /**
     * @param array<string,mixed> $file
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function acceptOne(int $batchId, array $file, array $input, bool $retain, int $userId): array
    {
        unset($userId);
        $storedName = (string) $file['stored_name'];
        $token = $this->tokenOfPreview((int) $file['preview_id']);
        $path = $this->previewDirectory($token) . '/' . $storedName;
        $display = (string) $file['original_filename'];
        $expected = (string) $file['content_sha256'];
        $retainedPath = null;
        try {
            $this->assertStoredName($storedName);
            if (!is_file($path)) {
                throw new ImportException('expired', 'The preview file is gone.');
            }
            $actual = hash_file('sha256', $path);
            if (!is_string($actual) || !hash_equals($expected, $actual)) {
                throw new ImportException('bad_csv', 'The preview file no longer matches its checksum.');
            }
            $size = filesize($path);
            if ($size === false || $size > $this->limits->maxFileBytes) {
                throw new ImportException('limit_file', 'The CSV exceeds the configured file size limit.');
            }
            $options = $this->optionsFor($file, $input);
            if ($retain) {
                $retainedName = bin2hex(random_bytes(16)) . '.csv';
                $this->assertStoredName($retainedName);
                $retainedPath = $this->importsDirectory() . '/' . $retainedName;
                if (!is_dir($this->importsDirectory()) && !mkdir($this->importsDirectory(), 0750, true)) {
                    throw new ImportException('bad_csv', 'Unable to store the original CSV.');
                }
                if (!copy($path, $retainedPath)) {
                    throw new ImportException('bad_csv', 'Unable to store the original CSV.');
                }
                $this->restrict($retainedPath);
            } else {
                $retainedName = null;
            }
            $this->pdo->beginTransaction();
            $now = Clock::nowUtcString();
            $this->pdo->prepare(
                'INSERT INTO import_files (
                    batch_id, original_filename, stored_name, byte_size, content_sha256, status,
                    row_count, host_count, error_summary, retain_original, created_at
                 ) VALUES (
                    :batch_id, :original_filename, :stored_name, :byte_size, :content_sha256, \'processing\',
                    0, 0, NULL, :retain_original, :created_at
                 )'
            )->execute([
                'batch_id' => $batchId,
                'original_filename' => $display,
                'stored_name' => $retainedName,
                'byte_size' => (int) $size,
                'content_sha256' => $expected,
                'retain_original' => $retain ? 1 : 0,
                'created_at' => $now,
            ]);
            $importFileId = (int) $this->pdo->lastInsertId();
            $this->claimDigest($expected, $importFileId, $now);
            $applied = $this->importer->apply($this->pdo, $importFileId, $path, $options, $this->limits);
            $this->pdo->prepare(
                'UPDATE import_files SET status = \'completed\', row_count = :row_count, host_count = :host_count WHERE id = :id'
            )->execute([
                'row_count' => $applied['row_count'],
                'host_count' => $applied['host_count'],
                'id' => $importFileId,
            ]);
            $this->pdo->commit();
            return [
                'filename' => $display,
                'status' => 'completed',
                'sha256' => $expected,
                'rows' => $applied['row_count'],
                'observations' => $applied['observation_count'],
                'error' => null,
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if (is_string($retainedPath) && is_file($retainedPath)) {
                @unlink($retainedPath);
            }
            $code = $e instanceof ImportException ? $e->errorCode : 'failed';
            $message = $e instanceof ImportException ? $e->getMessage() : 'Import failed.';
            $this->recordFailure($batchId, $display, $expected, (int) ($file['byte_size'] ?? 0), $retain, $code, $message);
            return [
                'filename' => $display,
                'status' => $code === 'duplicate' ? 'duplicate' : 'failed',
                'error_code' => $code,
                'sha256' => $expected,
                'rows' => 0,
                'observations' => 0,
                'error' => $message,
                'prior_scan_id' => $e instanceof ImportException ? $e->relatedId : null,
            ];
        }
    }

    /**
     * @param array<string,mixed> $file
     * @param array<string,mixed> $input
     */
    private function optionsFor(array $file, array $input): ImportOptions
    {
        $id = (string) $file['id'];
        $summary = is_array($file['summary'] ?? null) ? $file['summary'] : [];
        $suggested = '';
        $networks = $summary['networks'] ?? null;
        if (is_array($networks) && isset($networks[0]) && is_array($networks[0])) {
            $suggested = (string) ($networks[0]['label'] ?? '');
        }
        if ($suggested === '') {
            $suggested = NetworkLabel::fromFilename((string) $file['original_filename'])['label'];
        }
        $postedLabel = $input['network_label'][$id] ?? $input['network_label'][$file['id']] ?? null;
        $label = is_scalar($postedLabel) && trim((string) $postedLabel) !== '' ? trim((string) $postedLabel) : $suggested;
        $postedName = $input['scan_name'][$id] ?? null;
        $scanName = is_scalar($postedName) ? trim((string) $postedName) : null;
        $time = $this->chosenScanTime($id, $summary, $input);
        $confirm = $time !== null;
        $resolutions = [];
        $posted = $input['resolution'][$id] ?? null;
        if (is_array($posted)) {
            foreach ($posted as $key => $value) {
                if (!is_string($key) || preg_match('/^[a-f0-9]{16}$/', $key) !== 1 || !is_string($value)) {
                    continue;
                }
                if ($value === 'new') {
                    $resolutions[$key] = ['action' => 'new', 'asset_id' => null];
                } elseif (preg_match('/^existing:(\d+)$/', $value, $match) === 1) {
                    $resolutions[$key] = ['action' => 'existing', 'asset_id' => (int) $match[1]];
                }
            }
        }
        return new ImportOptions($label, $scanName !== '' ? $scanName : null, $time !== '' ? $time : null, $confirm, $resolutions);
    }

    /**
     * Detected scan time stays unless this file has its own date and time.
     * A shared manual time fills only files that have neither.
     *
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $input
     */
    private function chosenScanTime(string $id, array $summary, array $input): ?string
    {
        $postedUtc = $input['scan_started_at'][$id] ?? null;
        if (is_scalar($postedUtc) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', trim((string) $postedUtc)) === 1) {
            return trim((string) $postedUtc);
        }
        $zone = AppTime::normalizeZone(is_scalar($input['timezone'] ?? null) ? (string) $input['timezone'] : null);
        $status = $this->timeStatus($summary);
        $choice = $this->postedText(is_array($input['time_choice'] ?? null) ? ($input['time_choice'][$id] ?? null) : null);
        if ($status === 'conflict') {
            if ($choice === 'earliest') {
                return $this->utcStamp($summary['time_earliest'] ?? null);
            }
            if ($choice === 'latest') {
                return $this->utcStamp($summary['time_latest'] ?? null);
            }
            $date = $this->postedText(is_array($input['scan_date'] ?? null) ? ($input['scan_date'][$id] ?? null) : null);
            $clock = $this->postedText(is_array($input['scan_clock'] ?? null) ? ($input['scan_clock'][$id] ?? null) : null);
            if ($choice === 'manual' || $date !== '' || $clock !== '') {
                return AppTime::toUtc($date, $clock, $zone);
            }

            return null;
        }
        $date = $this->postedText(is_array($input['scan_date'] ?? null) ? ($input['scan_date'][$id] ?? null) : null);
        $clock = $this->postedText(is_array($input['scan_clock'] ?? null) ? ($input['scan_clock'][$id] ?? null) : null);
        if ($date !== '' || $clock !== '') {
            return AppTime::toUtc($date, $clock, $zone);
        }
        $detected = $summary['scan_started_at'] ?? null;
        if (is_string($detected) && $detected !== '' && $status !== 'missing') {
            return $detected;
        }
        $sharedDate = $this->postedText($input['shared_scan_date'] ?? null);
        $sharedClock = $this->postedText($input['shared_scan_clock'] ?? null);
        if ($sharedDate === '' && $sharedClock === '') {
            return null;
        }

        return AppTime::toUtc($sharedDate, $sharedClock, $zone);
    }

    /**
     * @param array<string, mixed> $summary
     */
    private function timeStatus(array $summary): string
    {
        $status = $summary['time_status'] ?? '';
        if (is_string($status) && in_array($status, ['detected', 'derived', 'missing', 'conflict'], true)) {
            return $status;
        }
        $warnings = is_array($summary['warnings'] ?? null) ? $summary['warnings'] : [];
        if (in_array('conflicting_scan_time', $warnings, true)) {
            return 'conflict';
        }
        $detected = $summary['scan_started_at'] ?? null;

        return is_string($detected) && $detected !== '' ? 'detected' : 'missing';
    }

    private function utcStamp(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function postedText(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function claimDigest(string $sha, int $importFileId, string $now): void
    {
        $existing = $this->pdo->prepare('SELECT import_file_id FROM imported_file_digests WHERE content_sha256 = :sha');
        $existing->execute(['sha' => $sha]);
        $prior = $existing->fetchColumn();
        if ($prior !== false) {
            $scan = $this->pdo->prepare('SELECT id FROM scans WHERE import_file_id = :id');
            $scan->execute(['id' => (int) $prior]);
            $scanId = $scan->fetchColumn();
            throw new ImportException(
                'duplicate',
                'This file was already imported.',
                $scanId === false ? null : (int) $scanId
            );
        }
        try {
            $this->pdo->prepare(
                'INSERT INTO imported_file_digests (content_sha256, import_file_id, created_at)
                 VALUES (:sha, :import_file_id, :created_at)'
            )->execute(['sha' => $sha, 'import_file_id' => $importFileId, 'created_at' => $now]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new ImportException('duplicate', 'This file was already imported.');
            }
            throw $e;
        }
    }

    private function recordFailure(
        int $batchId,
        string $filename,
        string $sha,
        int $size,
        bool $retain,
        string $code,
        string $message,
    ): void {
        $this->pdo->prepare(
            'INSERT INTO import_files (
                batch_id, original_filename, stored_name, byte_size, content_sha256, status,
                row_count, host_count, error_summary, retain_original, created_at
             ) VALUES (
                :batch_id, :original_filename, NULL, :byte_size, :content_sha256, :status,
                0, 0, :error_summary, :retain_original, :created_at
             )'
        )->execute([
            'batch_id' => $batchId,
            'original_filename' => $filename,
            'byte_size' => $size,
            'content_sha256' => $sha,
            'status' => $code === 'duplicate' ? 'duplicate' : 'failed',
            'error_summary' => substr($code, 0, 80),
            'retain_original' => $retain ? 1 : 0,
            'created_at' => Clock::nowUtcString(),
        ]);
    }

    /**
     * @param array{tmp_name:string,name:string,error:int,size:int} $upload
     * @return array{path:string,name:string,display:string,size:int,sha256:string}
     */
    private function storeUpload(string $dir, array $upload): array
    {
        $error = $upload['error'];
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new ImportException('limit_file', 'PHP rejected the upload because it exceeds upload_max_filesize or post_max_size.');
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new ImportException('bad_csv', 'The upload did not complete.');
        }
        $tmp = $upload['tmp_name'];
        if ($tmp === '' || !is_file($tmp)) {
            throw new ImportException('bad_csv', 'The uploaded file is missing.');
        }
        $size = filesize($tmp);
        if ($size === false || $size > $this->limits->maxFileBytes) {
            throw new ImportException('limit_file', 'The CSV exceeds the configured file size limit.');
        }
        $display = $this->displayName($upload['name']);
        if (!str_ends_with(strtolower($display), '.csv')) {
            throw new ImportException('bad_csv', 'Only .csv files can be imported.');
        }
        $name = bin2hex(random_bytes(16)) . '.csv';
        $dest = $dir . '/' . $name;
        if (!copy($tmp, $dest)) {
            throw new ImportException('bad_csv', 'Unable to store the preview.');
        }
        $this->restrict($dest);
        $sha = hash_file('sha256', $dest);
        if (!is_string($sha)) {
            throw new ImportException('bad_csv', 'Unable to hash the preview.');
        }
        return ['path' => $dest, 'name' => $name, 'display' => $display, 'size' => (int) $size, 'sha256' => $sha];
    }

    /**
     * @return array<string,mixed>
     */
    private function requirePreview(int $userId, string $token): array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            throw new ImportException('expired', 'Unknown preview.');
        }
        $statement = $this->pdo->prepare('SELECT * FROM import_previews WHERE token = :token');
        $statement->execute(['token' => $token]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) $row['user_id'] !== $userId) {
            throw new ImportException('expired', 'Unknown preview.');
        }
        if ((string) $row['expires_at'] < Clock::nowUtcString() || (string) $row['status'] !== 'open') {
            throw new ImportException('expired', 'This preview has expired.');
        }
        return $row;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function previewFiles(int $previewId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM import_preview_files WHERE preview_id = :id ORDER BY id');
        $statement->execute(['id' => $previewId]);
        return $this->assocRows($statement);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function assocRows(\PDOStatement $statement): array
    {
        $rows = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = $row;
        }
        return $rows;
    }

    private function tokenOfPreview(int $previewId): string
    {
        $statement = $this->pdo->prepare('SELECT token FROM import_previews WHERE id = :id');
        $statement->execute(['id' => $previewId]);
        $token = $statement->fetchColumn();
        if (!is_string($token) || preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            throw new ImportException('expired', 'Unknown preview.');
        }
        return $token;
    }

    private function previewDirectory(string $token): string
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            throw new ImportException('expired', 'Unknown preview.');
        }
        return $this->projectRoot . '/storage/tmp/nessus-preview/' . $token;
    }

    private function importsDirectory(): string
    {
        return $this->projectRoot . '/storage/imports';
    }

    private function assertStoredName(string $name): void
    {
        if (preg_match('/^[a-f0-9]{32}\.csv$/', $name) !== 1) {
            throw new ImportException('bad_csv', 'Refusing an unsafe stored filename.');
        }
    }

    private function displayName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = str_replace("\0", '', $base);
        $clean = preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', $base);
        $clean = is_string($clean) ? trim($clean, '. ') : '';
        if ($clean === '' || $clean === '.' || $clean === '..') {
            return 'import.csv';
        }
        return substr($clean, 0, 180);
    }

    private function restrict(string $path): void
    {
        @chmod($path, 0640);
    }

    private function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $root = $this->projectRoot . '/storage/tmp/nessus-preview';
        $realRoot = realpath($root);
        $realDir = realpath($dir);
        if ($realRoot === false || $realDir === false || !str_starts_with($realDir, $realRoot)) {
            return;
        }
        foreach (scandir($realDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $realDir . '/' . $entry;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($realDir);
    }
}
