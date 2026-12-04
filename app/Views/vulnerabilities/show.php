<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var callable(?string): string $when */
/** @var array<string, mixed> $finding */
$latest = $finding['observations'][0] ?? null;
?>
<div class="sd-card">
    <h1 class="h3"><?= $e((string) $finding['plugin_id']) ?> <?= $e((string) $finding['plugin_name']) ?></h1>
    <p>
        <?= $e($t('severity.' . (string) $finding['current_severity'])) ?>
        · <a href="/hosts/<?= $e((string) $finding['asset_id']) ?>"><?= $e((string) ($finding['label'] ?? '')) ?></a>
        · <?= $e((string) $finding['protocol']) ?>/<?= $e((string) $finding['port']) ?>
    </p>
    <p><?= $e($t('findings.first_seen')) ?> <span class="sd-time"><?= $e($when(is_string($finding['first_seen'] ?? null) ? $finding['first_seen'] : null)) ?></span> · <?= $e($t('findings.last_seen')) ?> <span class="sd-time"><?= $e($when(is_string($finding['last_seen'] ?? null) ? $finding['last_seen'] : null)) ?></span></p>
    <p><?= $e($t('findings.cve')) ?>: <?= $e(implode(', ', $finding['cves'])) ?></p>
    <?php if (is_array($latest)): ?>
        <h2 class="h5"><?= $e($t('findings.synopsis')) ?></h2>
        <p><?= $e((string) ($latest['synopsis'] ?? '')) ?></p>
        <h2 class="h5"><?= $e($t('findings.description')) ?></h2>
        <p><?= $e((string) ($latest['description'] ?? '')) ?></p>
        <h2 class="h5"><?= $e($t('findings.solution')) ?></h2>
        <p><?= $e((string) ($latest['solution'] ?? '')) ?></p>
        <h2 class="h5"><?= $e($t('findings.references')) ?></h2>
        <p><?= $e((string) ($latest['see_also'] ?? '')) ?></p>
        <h2 class="h5"><?= $e($t('findings.output')) ?></h2>
        <pre class="sd-card"><?= $e((string) ($latest['plugin_output'] ?? '')) ?></pre>
    <?php endif; ?>
    <h2 class="h5"><?= $e($t('findings.history')) ?></h2>
    <div class="table-responsive">
    <table class="table table-striped table-hover align-middle sd-table">
        <thead><tr><th><?= $e($t('findings.observed')) ?></th><th><?= $e($t('findings.imported')) ?></th><th><?= $e($t('findings.severity')) ?></th><th><?= $e($t('filter.network')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($finding['observations'] as $observation): ?>
            <tr>
                <td class="sd-time"><?= $e($when(is_string($observation['observed_at'] ?? null) ? $observation['observed_at'] : null)) ?></td>
                <td class="sd-time"><?= $e($when(is_string($observation['imported_at'] ?? null) ? $observation['imported_at'] : null)) ?></td>
                <td><?= $e($t('severity.' . (string) $observation['severity'])) ?><?php if (!empty($observation['cvss_score'])): ?> (CVSS <?= $e((string) $observation['cvss_version']) ?> <?= $e((string) $observation['cvss_score']) ?>)<?php endif; ?></td>
                <td><?= $e((string) ($observation['network_label'] ?? '')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p class="text-body-secondary"><?= $e($t('dashboard.not_proof')) ?></p>
</div>
