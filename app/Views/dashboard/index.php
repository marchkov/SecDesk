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
        <?php
        $shown = [];
        foreach (['critical', 'high', 'medium', 'low', 'info'] as $severity) {
            if ($severity === 'info' && empty($filter['include_info'])) {
                continue;
            }
            $shown[$severity] = (int) ($severities[$severity] ?? 0);
        }
        $chartTotal = array_sum($shown);
        $chartIcons = ['critical' => 'shield-alert', 'high' => 'shield-alert', 'medium' => 'shield-alert', 'low' => 'info', 'info' => 'info'];
        $summary = [
            'assets' => ['icon' => 'server', 'tip' => 'dashboard.tip_assets'],
            'findings' => ['icon' => 'shield-alert', 'tip' => 'dashboard.tip_findings'],
            'observations' => ['icon' => 'scan-line', 'tip' => 'dashboard.tip_observations'],
        ];
        ?>
        <div class="row g-3">
            <?php foreach ($shown as $severity => $count): ?>
                <div class="col-6 col-lg">
                    <a class="sd-metric sd-sev-<?= $e($severity) ?>" href="<?= $e($query(['severity' => $severity, 'include_info' => $severity === 'info' || !empty($filter['include_info']) ? '1' : '0'])) ?>">
                        <?= \SecDesk\Support\Icon::render($chartIcons[$severity]) ?>
                        <span><?= $e($t('severity.' . $severity)) ?></span>
                        <strong><?= $e(number_format($count)) ?></strong>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="row g-3 mt-1">
            <?php foreach ($summary as $key => $meta): ?>
                <div class="col-md-4">
                    <div class="sd-metric" title="<?= $e($t($meta['tip'])) ?>">
                        <?= \SecDesk\Support\Icon::render($meta['icon']) ?>
                        <span><?= $e($t('dashboard.' . $key)) ?></span>
                        <strong><?= $e(number_format((int) ($dashboard[$key] ?? 0))) ?></strong>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="row g-3 mt-1">
            <div class="col-lg-5">
                <h2 class="h6"><?= $e($t('dashboard.severity_chart')) ?></h2>
                <?php if ($chartTotal === 0): ?>
                    <p class="text-body-secondary"><?= $e($t('dashboard.chart_empty')) ?></p>
                <?php else: ?>
                    <?php
                    $angle = 0.0;
                    $colors = ['critical' => '#dc3545', 'high' => '#fd7e14', 'medium' => '#ffc107', 'low' => '#0d6efd', 'info' => '#6c757d'];
                    $segments = '';
                    foreach ($shown as $severity => $count) {
                        if ($count === 0) {
                            continue;
                        }
                        $sweep = ($count / $chartTotal) * 100;
                        $start = $angle;
                        $angle += $sweep;
                        $segments .= '<circle class="sd-donut-seg" pathLength="100" cx="21" cy="21" r="15.9" stroke="' . $colors[$severity] . '" stroke-dasharray="' . $e((string) round($sweep, 2)) . ' 100" stroke-dashoffset="' . $e((string) round(25 - $start, 2)) . '"></circle>';
                    }
                    ?>
                    <div class="d-flex align-items-center gap-3">
                        <svg class="sd-donut" viewBox="0 0 42 42" role="img" aria-label="<?= $e($t('dashboard.severity_chart')) ?>">
                            <circle class="sd-donut-track" cx="21" cy="21" r="15.9"></circle>
                            <?= $segments ?>
                        </svg>
                        <ul class="list-unstyled mb-0 small">
                            <?php foreach ($shown as $severity => $count): ?>
                                <li><span class="sd-swatch sd-sev-<?= $e($severity) ?>"></span> <?= $e($t('severity.' . $severity)) ?> <?= $e(number_format($count)) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </div>
            <div class="col-lg-7">
                <h2 class="h6"><?= $e($t('dashboard.network_chart')) ?></h2>
                <?php $ranked = is_array($dashboard['chart_networks'] ?? null) ? $dashboard['chart_networks'] : []; ?>
                <?php if ($ranked === []): ?>
                    <p class="text-body-secondary"><?= $e($t('dashboard.chart_empty')) ?></p>
                <?php else: ?>
                    <?php $maxFindings = max(1, ...array_map(static fn (array $row): int => (int) $row['findings'], $ranked)); ?>
                    <?php foreach ($ranked as $network): ?>
                        <div class="sd-bar-row">
                            <span><?= $e((string) $network['label']) ?></span>
                            <svg class="sd-bar" viewBox="0 0 100 8" preserveAspectRatio="none" role="img" aria-label="<?= $e((string) $network['label']) ?>">
                                <rect width="<?= $e((string) max(2, (int) round(((int) $network['findings'] / $maxFindings) * 100))) ?>" height="8"></rect>
                            </svg>
                            <strong><?= $e(number_format((int) $network['findings'])) ?></strong>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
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
