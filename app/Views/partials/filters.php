<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var array<string, mixed> $filter */
/** @var list<array{id:int,label:string}> $networkOptions */
/** @var string $action */
$filter = is_array($filter ?? null) ? $filter : [];
$networkOptions = is_array($networkOptions ?? null) ? $networkOptions : [];
?>
<form method="get" action="<?= $e($action) ?>" class="row g-2 align-items-end mb-3">
    <?php if (!empty($filter['per_page'])): ?>
        <input type="hidden" name="per_page" value="<?= $e((string) $filter['per_page']) ?>">
    <?php endif; ?>
    <div class="col-md-2">
        <label class="form-label" for="filter-from"><?= $e($t('filter.from')) ?></label>
        <input class="form-control" id="filter-from" type="date" name="from" value="<?= $e((string) ($filter['from'] ?? '')) ?>">
    </div>
    <div class="col-md-2">
        <label class="form-label" for="filter-to"><?= $e($t('filter.to')) ?></label>
        <input class="form-control" id="filter-to" type="date" name="to" value="<?= $e((string) ($filter['to'] ?? '')) ?>">
    </div>
    <div class="col-md-3">
        <label class="form-label" for="filter-network"><?= $e($t('filter.network')) ?></label>
        <select class="form-select" id="filter-network" name="network">
            <option value=""><?= $e($t('filter.any')) ?></option>
            <?php foreach ($networkOptions as $network): ?>
                <option value="<?= $e((string) $network['id']) ?>"<?= (int) ($filter['network'] ?? 0) === (int) $network['id'] ? ' selected' : '' ?>><?= $e((string) $network['label']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="filter-host"><?= $e($t('filter.host')) ?></label>
        <input class="form-control" id="filter-host" type="text" name="host" value="<?= $e((string) ($filter['host'] ?? '')) ?>">
    </div>
    <div class="col-md-2 form-check mt-4">
        <input class="form-check-input" id="filter-info" type="checkbox" name="include_info" value="1"<?= !empty($filter['include_info']) ? ' checked' : '' ?>>
        <label class="form-check-label" for="filter-info"><?= $e($t('dashboard.include_info')) ?></label>
    </div>
    <div class="col-12">
        <button class="btn btn-primary" type="submit"><?= $e($t('dashboard.apply')) ?></button>
        <a class="btn btn-outline-secondary" href="<?= $e($action) ?>"><?= $e($t('filter.clear')) ?></a>
    </div>
</form>
<?php
$active = [];
if (($filter['from'] ?? '') !== '') {
    $active[] = $t('filter.from') . ' ' . (string) $filter['from'];
}
if (($filter['to'] ?? '') !== '') {
    $active[] = $t('filter.to') . ' ' . (string) $filter['to'];
}
if ((int) ($filter['network'] ?? 0) > 0) {
    $active[] = $t('filter.network') . ' #' . (string) $filter['network'];
}
if (($filter['host'] ?? '') !== '') {
    $active[] = $t('filter.host') . ' ' . (string) $filter['host'];
}
if (($filter['severity'] ?? '') !== '') {
    $active[] = $t('findings.severity') . ' ' . $t('severity.' . (string) $filter['severity']);
}
if (!empty($filter['include_info'])) {
    $active[] = $t('dashboard.include_info');
}
?>
<?php if ($active !== []): ?>
    <p class="text-body-secondary"><strong><?= $e($t('dashboard.filters')) ?>:</strong> <?= $e(implode(' · ', $active)) ?></p>
<?php endif; ?>
