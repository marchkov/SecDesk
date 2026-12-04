<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var callable(?string): string $when */
/** @var array{rows:list<array<string,mixed>>,page:int,pages:int} $pageData */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('hosts.title')) ?></h1>
    <form method="get" action="/hosts" class="row g-2 mb-3">
        <div class="col-md-6">
            <input class="form-control" type="text" name="host" value="<?= $e((string) ($hostQuery ?? '')) ?>" placeholder="<?= $e($t('filter.host')) ?>">
        </div>
        <div class="col-md-2"><button class="btn btn-primary" type="submit"><?= $e($t('dashboard.apply')) ?></button></div>
    </form>
    <?php if ($pageData['rows'] === []): ?>
        <p><?= $e($t('hosts.none')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
        <table class="table table-striped table-hover align-middle sd-table">
            <thead class="sd-sticky-head">
            <tr>
                <th><?= $e($t('hosts.hostname')) ?></th>
                <th><?= $e($t('hosts.addresses')) ?></th>
                <th><?= $e($t('hosts.networks')) ?></th>
                <th><?= $e($t('hosts.last_seen')) ?></th>
                <th><?= $e($t('findings.severity')) ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($pageData['rows'] as $host): ?>
                <tr>
                    <td><a href="/hosts/<?= $e((string) $host['id']) ?>"><?= $e((string) ($host['label'] ?? '')) ?></a></td>
                    <td><?= $e(implode(', ', array_map(static fn (array $a): string => (string) $a['address'], $host['addresses']))) ?></td>
                    <td><?= $e(implode(', ', $host['networks'])) ?></td>
                    <td class="sd-time"><?= $e($when(isset($host['last_seen']) && is_string($host['last_seen']) ? $host['last_seen'] : null)) ?></td>
                    <td>
                        <?php foreach (['critical', 'high', 'medium', 'low'] as $severity): ?>
                            <?= $e($t('severity.' . $severity)) ?> <?= $e((string) ($host['severities'][$severity] ?? 0)) ?>
                        <?php endforeach; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php $pageAction = '/hosts'; require __DIR__ . '/../partials/pagination.php'; ?>
    <?php endif; ?>
</div>
