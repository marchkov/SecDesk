<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var array<string, mixed> $network */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e((string) $network['label']) ?></h1>
    <p class="text-body-secondary">
        <?= $e($t('networks.vlan')) ?>: <?= $e($network['vlan_id'] === null || $network['vlan_id'] === '' ? '—' : (string) $network['vlan_id']) ?>
        · <?= $e($t('networks.cidr')) ?>: <?= $e(is_string($network['cidr']) && $network['cidr'] !== '' ? $network['cidr'] : $t('networks.empty_cidr')) ?>
    </p>
    <h2 class="h5"><?= $e($t('networks.hosts')) ?></h2>
    <ul>
        <?php foreach ($network['hosts'] as $host): ?>
            <li><a href="/hosts/<?= $e((string) $host['id']) ?>"><?= $e((string) ($host['hostname'] ?: $host['display_name'])) ?></a></li>
        <?php endforeach; ?>
    </ul>
    <h2 class="h5"><?= $e($t('networks.findings')) ?></h2>
    <ul>
        <?php foreach ($network['findings'] as $finding): ?>
            <li>
                <a href="/vulnerabilities/<?= $e((string) $finding['id']) ?>"><?= $e((string) $finding['plugin_id']) ?> <?= $e((string) $finding['plugin_name']) ?></a>
                · <?= $e($t('severity.' . (string) $finding['current_severity'])) ?>
                · <?= $e((string) $finding['display_name']) ?>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
