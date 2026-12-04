<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var callable(?string): string $when */
/** @var array{rows:list<array<string,mixed>>,page:int,pages:int,filter:array<string,mixed>} $pageData */
/** @var list<array{id:int,label:string}> $networkOptions */
$filter = $pageData['filter'];
$action = '/vulnerabilities';
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('findings.title')) ?></h1>
    <?php require __DIR__ . '/../partials/filters.php'; ?>
    <?php if ($pageData['rows'] === []): ?>
        <p><?= $e($t('findings.none')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle sd-table">
                <thead class="sd-sticky-head">
                <tr>
                    <th><?= $e($t('findings.plugin')) ?></th>
                    <th><?= $e($t('findings.severity')) ?></th>
                    <th><?= $e($t('findings.cve')) ?></th>
                    <th><?= $e($t('findings.host')) ?></th>
                    <th><?= $e($t('findings.protocol')) ?></th>
                    <th><?= $e($t('findings.port')) ?></th>
                    <th><?= $e($t('findings.first_seen')) ?></th>
                    <th><?= $e($t('findings.last_seen')) ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($pageData['rows'] as $row): ?>
                    <tr>
                        <td><a href="/vulnerabilities/<?= $e((string) $row['id']) ?>"><?= $e((string) $row['plugin_id']) ?> <?= $e((string) $row['plugin_name']) ?></a></td>
                        <td><?= $e($t('severity.' . (string) $row['current_severity'])) ?></td>
                        <td><?= $e(implode(', ', $row['cves'])) ?></td>
                        <td><a href="/hosts/<?= $e((string) $row['asset_id']) ?>"><?= $e((string) ($row['label'] ?? '')) ?></a></td>
                        <td><?= $e((string) $row['protocol']) ?></td>
                        <td><?= $e((string) $row['port']) ?></td>
                        <td class="sd-time"><?= $e($when(is_string($row['first_seen'] ?? null) ? $row['first_seen'] : null)) ?></td>
                        <td class="sd-time"><?= $e($when(is_string($row['last_seen'] ?? null) ? $row['last_seen'] : null)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php $pageAction = '/vulnerabilities'; require __DIR__ . '/../partials/pagination.php'; ?>
    <?php endif; ?>
</div>
