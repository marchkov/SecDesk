<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var array<string, mixed> $dashboard */
/** @var list<array{id:int,label:string}> $networkOptions */
$filter = is_array($dashboard['filter'] ?? null) ? $dashboard['filter'] : [];
$severities = is_array($dashboard['severities'] ?? null) ? $dashboard['severities'] : [];
$query = static function (array $extra) use ($filter): string {
    $params = [
        'from' => (string) ($filter['from'] ?? ''),
        'to' => (string) ($filter['to'] ?? ''),
        'network' => (string) ($filter['network'] ?? ''),
        'host' => (string) ($filter['host'] ?? ''),
        'include_info' => !empty($filter['include_info']) ? '1' : '0',
    ];
    foreach ($extra as $key => $value) {
        $params[$key] = (string) $value;
    }
    return '/vulnerabilities?' . http_build_query($params);
};
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('dashboard.title')) ?></h1>
    <?php $action = '/dashboard'; require __DIR__ . '/../partials/filters.php'; ?>
    <?php if (empty($dashboard['has_scans'])): ?>
        <div class="sd-callout mt-3">
            <strong><?= $e($t('dashboard.no_scans')) ?></strong>
            <p class="mb-0 mt-2"><?= $e($t('dashboard.empty')) ?></p>
        </div>
    <?php else: ?>
        <div class="row g-3">
            <?php foreach (['critical', 'high', 'medium', 'low', 'info'] as $severity): ?>
                <?php if ($severity === 'info' && empty($filter['include_info'])) { continue; } ?>
                <div class="col-6 col-md">
                    <a class="sd-card d-block text-decoration-none h-100" href="<?= $e($query(['severity' => $severity, 'include_info' => $severity === 'info' ? '1' : ($filter['include_info'] ?? '0')])) ?>">
                        <div class="text-body-secondary"><?= $e($t('severity.' . $severity)) ?></div>
                        <div class="fs-3"><?= $e((string) ($severities[$severity] ?? 0)) ?></div>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="row g-3 mt-1">
            <div class="col-md-4"><div class="sd-card"><div class="text-body-secondary"><?= $e($t('dashboard.assets')) ?></div><div class="fs-4"><?= $e((string) ($dashboard['assets'] ?? 0)) ?></div></div></div>
            <div class="col-md-4"><div class="sd-card"><div class="text-body-secondary"><?= $e($t('dashboard.findings')) ?></div><div class="fs-4"><?= $e((string) ($dashboard['findings'] ?? 0)) ?></div></div></div>
            <div class="col-md-4"><div class="sd-card"><div class="text-body-secondary"><?= $e($t('dashboard.observations')) ?></div><div class="fs-4"><?= $e((string) ($dashboard['observations'] ?? 0)) ?></div></div></div>
        </div>
        <h2 class="h5 mt-4"><?= $e($t('dashboard.networks')) ?></h2>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th><?= $e($t('networks.title')) ?></th><th><?= $e($t('networks.hosts')) ?></th><th><?= $e($t('networks.findings')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($dashboard['networks'] ?? [] as $network): ?>
                    <tr>
                        <td><a href="/networks/<?= $e((string) $network['id']) ?>"><?= $e((string) $network['label']) ?></a></td>
                        <td><?= $e((string) $network['hosts']) ?></td>
                        <td><?= $e((string) $network['findings']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <p class="text-body-secondary mt-3 mb-0"><?= $e($t('dashboard.not_proof')) ?></p>
</div>
