<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var list<array<string, mixed>> $scans */
/** @var list<array<string, mixed>> $batches */
/** @var int $highlight */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('scans.title')) ?></h1>
    <?php if ($scans === []): ?>
        <p><?= $e($t('scans.none')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead>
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
                <?php foreach ($scans as $scan): ?>
                    <tr>
                        <td><a href="/scans/<?= $e((string) $scan['id']) ?>"><?= $e((string) $scan['name']) ?></a></td>
                        <td><?= $e((string) ($scan['started_at'] ?? '')) ?></td>
                        <td><?= $e((string) $scan['imported_at']) ?></td>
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
    <?php endif; ?>
    <h2 class="h5 mt-4"><?= $e($t('scans.history')) ?></h2>
    <?php foreach ($batches as $batch): ?>
        <section class="mb-3<?= (int) $batch['id'] === $highlight ? ' sd-callout' : '' ?>">
            <strong><?= $e($t('scans.batch')) ?> <?= $e((string) $batch['id']) ?></strong>
            <?= $e((string) $batch['status']) ?> · <?= $e((string) $batch['created_at']) ?> · <?= $e((string) $batch['username']) ?>
            <ul class="mb-0">
                <?php foreach ($batch['files'] as $file): ?>
                    <li><?= $e((string) $file['original_filename']) ?> — <?= $e((string) $file['status']) ?><?php if (!empty($file['error_summary'])): ?> — <?= $e((string) $file['error_summary']) ?><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endforeach; ?>
</div>
