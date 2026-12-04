<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var callable(?string): string $when */
/** @var array<string, mixed> $scans */
/** @var array<string, mixed> $batches */
/** @var array<string, mixed> $pageQuery */
$scanRows = is_array($scans['rows'] ?? null) ? $scans['rows'] : [];
$batchRows = is_array($batches['rows'] ?? null) ? $batches['rows'] : [];
/** @var int $highlight */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('scans.title')) ?></h1>
    <?php if ($scanRows === []): ?>
        <p><?= $e($t('scans.none')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle sd-table">
                <thead class="sd-sticky-head">
                <tr>
                    <th><?= $e($t('scans.name')) ?></th>
                    <th><?= $e($t('scans.started')) ?></th>
                    <th><?= $e($t('scans.imported')) ?></th>
                    <th><?= $e($t('scans.file')) ?></th>
                    <th><?= $e($t('scans.hosts')) ?></th>
                    <th><?= $e($t('severity.critical')) ?></th>
                    <th><?= $e($t('severity.high')) ?></th>
                    <th><?= $e($t('severity.medium')) ?></th>
                    <th><?= $e($t('severity.low')) ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($scanRows as $scan): ?>
                    <tr>
                        <td><a href="/scans/<?= $e((string) $scan['id']) ?>"><?= $e((string) $scan['name']) ?></a></td>
                        <td class="sd-time"><?= $e($when(is_string($scan['started_at'] ?? null) ? $scan['started_at'] : null)) ?></td>
                        <td class="sd-time"><?= $e($when(is_string($scan['imported_at'] ?? null) ? $scan['imported_at'] : null)) ?></td>
                        <td><?= $e((string) ($scan['original_filename'] ?? '')) ?></td>
                        <td><?= $e((string) $scan['hosts']) ?></td>
                        <td><?= $e((string) $scan['critical']) ?></td>
                        <td><?= $e((string) $scan['high']) ?></td>
                        <td><?= $e((string) $scan['medium']) ?></td>
                        <td><?= $e((string) $scan['low']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php $pageData = $scans; $pageAction = '/scans'; require __DIR__ . '/../partials/pagination.php'; ?>
    <?php endif; ?>
    <h2 class="h5 mt-4"><?= $e($t('scans.history')) ?></h2>
    <?php foreach ($batchRows as $batch): ?>
        <section class="mb-3<?= (int) $batch['id'] === $highlight ? ' sd-callout' : '' ?>">
            <strong><?= $e($t('scans.batch')) ?> <?= $e((string) $batch['id']) ?></strong>
            <?php $batchKey = 'import.batch.' . (string) $batch['status']; ?>
            <?= $e($t($batchKey) === $batchKey ? (string) $batch['status'] : $t($batchKey)) ?> · <span class="sd-time"><?= $e($when(is_string($batch['created_at'] ?? null) ? $batch['created_at'] : null)) ?></span> · <?= $e((string) $batch['username']) ?>
            <ul class="mb-0">
                <?php foreach ($batch['files'] as $file): ?>
                    <li>
                        <?= $e((string) $file['original_filename']) ?> —
                        <?php if ((string) $file['status'] === 'duplicate'): ?>
                            <?= $e($t('import.skipped_duplicate')) ?>
                            <?php if (!empty($file['prior_scan_id'])): ?>
                                <a href="/scans/<?= $e((string) $file['prior_scan_id']) ?>"><?= $e($t('import.original_scan')) ?></a>
                            <?php endif; ?>
                        <?php else: ?>
                            <?php $statusKey = 'import.file.' . (string) $file['status']; ?>
                            <?= $e($t($statusKey) === $statusKey ? (string) $file['status'] : $t($statusKey)) ?>
                            <?php $code = (string) ($file['error_summary'] ?? ''); ?>
                            <?php if ($code !== ''): ?>
                                <?php $errKey = 'import.err.' . $code; ?>
                                — <?= $e($t($errKey) === $errKey ? $code : $t($errKey)) ?>
                            <?php endif; ?>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endforeach; ?>
    <?php $pageData = $batches; $pageAction = '/scans'; $pageParam = 'batch_page'; require __DIR__ . '/../partials/pagination.php'; ?>
</div>
