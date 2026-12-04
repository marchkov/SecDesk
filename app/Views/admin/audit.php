<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var callable(?string): string $when */
/** @var array<string, mixed> $pageData */
/** @var array<string, mixed> $pageQuery */
$entries = is_array($pageData['rows'] ?? null) ? $pageData['rows'] : [];
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('audit.title')) ?></h1>
    <div class="table-responsive">
        <table class="table table-sm table-striped table-hover align-middle sd-table">
            <thead class="sd-sticky-head">
            <tr>
                <th><?= $e($t('audit.time')) ?></th>
                <th>Actor</th>
                <th>Action</th>
                <th>Target</th>
                <th>IP</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($entries as $entry): ?>
                <tr>
                    <td class="sd-time"><?= $e($when(is_string($entry['created_at'] ?? null) ? $entry['created_at'] : null)) ?></td>
                    <td><?= $e((string) ($entry['actor_username'] ?? '-')) ?></td>
                    <td><?= $e((string) $entry['action']) ?></td>
                    <td><?= $e(trim((string) ($entry['target_type'] ?? '') . ' ' . (string) ($entry['target_id'] ?? ''))) ?></td>
                    <td><?= $e((string) ($entry['ip_address'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php $pageAction = '/admin/audit'; require __DIR__ . '/../partials/pagination.php'; ?>
</div>
