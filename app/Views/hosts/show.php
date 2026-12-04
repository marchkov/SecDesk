<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var callable(?string): string $when */
/** @var array<string, mixed> $host */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e((string) ($host['label'] ?? '')) ?></h1>
    <?php if (is_array($host['identities'] ?? null) && $host['identities'] !== []): ?>
        <p class="mb-2"><?= $e($t('hosts.aliases')) ?>:
            <?php foreach ($host['identities'] as $identity): ?>
                <span class="me-2"><?= $e((string) $identity['identity_key']) ?> <span class="text-body-secondary">(<?= $e($t('hosts.kind.' . (string) $identity['identity_kind'])) ?>)</span></span>
            <?php endforeach; ?>
        </p>
    <?php endif; ?>
    <p><?= $e($t('hosts.addresses')) ?>:
        <?php foreach ($host['addresses'] as $address): ?>
            <?= $e((string) $address['address']) ?> <span class="text-body-secondary sd-time">(<?= $e($when(is_string($address['first_seen'] ?? null) ? $address['first_seen'] : null)) ?> – <?= $e($when(is_string($address['last_seen'] ?? null) ? $address['last_seen'] : null)) ?>)</span>
        <?php endforeach; ?>
    </p>
    <p><?= $e($t('hosts.networks')) ?>: <?= $e(implode(', ', $host['networks'])) ?></p>
    <h2 class="h5"><?= $e($t('hosts.findings')) ?></h2>
    <div class="table-responsive">
    <table class="table table-striped table-hover align-middle sd-table">
        <thead><tr><th><?= $e($t('findings.plugin')) ?></th><th><?= $e($t('findings.severity')) ?></th><th><?= $e($t('findings.port')) ?></th><th><?= $e($t('findings.last_seen')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($host['findings'] as $finding): ?>
            <tr>
                <td><a href="/vulnerabilities/<?= $e((string) $finding['id']) ?>"><?= $e((string) $finding['plugin_id']) ?> <?= $e((string) $finding['plugin_name']) ?></a></td>
                <td><?= $e($t('severity.' . (string) $finding['current_severity'])) ?></td>
                <td><?= $e((string) $finding['protocol']) ?>/<?= $e((string) $finding['port']) ?></td>
                <td class="sd-time"><?= $e($when(is_string($finding['last_seen'] ?? null) ? $finding['last_seen'] : null)) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
