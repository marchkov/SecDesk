<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var list<array<string, mixed>> $networks */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('networks.title')) ?></h1>
    <?php if ($networks === []): ?>
        <p><?= $e($t('networks.none')) ?></p>
    <?php else: ?>
        <table class="table">
            <thead>
            <tr>
                <th><?= $e($t('networks.title')) ?></th>
                <th><?= $e($t('networks.vlan')) ?></th>
                <th><?= $e($t('networks.cidr')) ?></th>
                <th><?= $e($t('networks.hosts')) ?></th>
                <th><?= $e($t('networks.findings')) ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($networks as $network): ?>
                <tr>
                    <td><a href="/networks/<?= $e((string) $network['id']) ?>"><?= $e((string) $network['label']) ?></a></td>
                    <td><?= $e($network['vlan_id'] === null || $network['vlan_id'] === '' ? '—' : (string) $network['vlan_id']) ?></td>
                    <td><?= $e(is_string($network['cidr']) && $network['cidr'] !== '' ? $network['cidr'] : $t('networks.empty_cidr')) ?></td>
                    <td><?= $e((string) $network['hosts']) ?></td>
                    <td><?= $e((string) $network['findings']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
