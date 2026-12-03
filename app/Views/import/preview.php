<?php

declare(strict_types=1);

use SecDesk\Support\AppTime;
use SecDesk\Support\Icon;

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var string $token */
/** @var list<array<string, mixed>> $files */
/** @var string $timezone */
$timezone = AppTime::normalizeZone(isset($timezone) ? (string) $timezone : null);
$needsShared = false;
foreach ($files as $file) {
    $summary = is_array($file['summary'] ?? null) ? $file['summary'] : [];
    if (in_array('missing_scan_time', $summary['warnings'] ?? [], true) || ($summary['scan_started_at'] ?? '') === '') {
        $needsShared = true;
    }
}
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('import.title')) ?></h1>
    <p><?= $e($t('import.preview_help', ['zone' => $timezone])) ?></p>
    <?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e((string) $error) ?></div><?php endif; ?>
    <form method="post" action="/import/<?= $e($token) ?>" data-preview-form data-need-time="<?= $e($t('import.client.need_time')) ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf ?? '') ?>">
        <input type="hidden" name="timezone" value="<?= $e($timezone) ?>">
        <input type="hidden" name="retain_original" value="0">
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="retain_original" value="1" id="retain" checked>
            <label class="form-check-label" for="retain"><?= $e($t('import.retain')) ?></label>
        </div>
        <?php if ($needsShared): ?>
            <section class="border rounded p-3 mb-3">
                <h2 class="h6"><?= Icon::render('calendar') ?><?= $e($t('import.shared_time')) ?></h2>
                <p class="text-body-secondary"><?= $e($t('import.shared_time_help')) ?></p>
                <div class="row g-2">
                    <div class="col-md-4"><input class="form-control" type="date" name="shared_scan_date" data-shared-date></div>
                    <div class="col-md-3"><input class="form-control" type="time" name="shared_scan_clock" data-shared-clock></div>
                    <div class="col-md-5"><button class="btn btn-outline-secondary" type="button" data-apply-shared><?= $e($t('import.apply_shared')) ?></button></div>
                </div>
            </section>
        <?php endif; ?>
        <?php foreach ($files as $file): ?>
            <?php $summary = is_array($file['summary'] ?? null) ? $file['summary'] : []; ?>
            <?php $id = (string) $file['id']; ?>
            <?php $suggested = (string) (($summary['networks'][0]['label'] ?? '') ?: $file['original_filename']); ?>
            <?php $local = AppTime::fromUtc(is_string($summary['scan_started_at'] ?? null) ? $summary['scan_started_at'] : null, $timezone); ?>
            <?php $detected = ($summary['scan_started_at'] ?? '') !== ''; ?>
            <section class="border rounded p-3 mb-3" data-file-card data-detected="<?= $detected ? '1' : '0' ?>">
                <h2 class="h5"><?= $e((string) $file['original_filename']) ?></h2>
                <p class="mb-2"><?= $e($t('import.rows')) ?> <?= $e((string) ($summary['row_count'] ?? 0)) ?> · <?= $e($t('import.hosts')) ?> <?= $e((string) ($summary['host_count'] ?? 0)) ?></p>
                <?php if ($detected): ?>
                    <p><?= $e($t('import.detected_time')) ?> <strong><?= $e($local['date'] . ' ' . $local['time']) ?></strong> <span class="text-body-secondary">(<?= $e($timezone) ?>)</span></p>
                    <p class="text-body-secondary"><?= $e($t('import.scan_not_import', ['utc' => (string) $summary['scan_started_at']])) ?></p>
                <?php elseif (in_array('conflicting_scan_time', $summary['warnings'] ?? [], true)): ?>
                    <div class="alert alert-warning"><?= $e($t('import.conflict_time')) ?></div>
                <?php else: ?>
                    <p class="text-body-secondary"><?= $e($t('import.missing_time_help')) ?></p>
                <?php endif; ?>
                <div class="mb-2">
                    <label class="form-label"><?= $e($t('import.network')) ?></label>
                    <input class="form-control" name="network_label[<?= $e($id) ?>]" value="<?= $e($suggested) ?>">
                </div>
                <div class="mb-2">
                    <label class="form-label"><?= $e($t('import.scan_name')) ?></label>
                    <input class="form-control" name="scan_name[<?= $e($id) ?>]" value="<?= $e((string) ($summary['scan_name'] ?? '')) ?>">
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-md-4">
                        <label class="form-label"><?= $e($t('import.scan_date')) ?></label>
                        <input class="form-control" type="date" name="scan_date[<?= $e($id) ?>]" value="<?= $e($local['date']) ?>" data-scan-date<?= $detected ? '' : ' data-manual-date' ?>>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?= $e($t('import.scan_clock')) ?></label>
                        <input class="form-control" type="time" name="scan_clock[<?= $e($id) ?>]" value="<?= $e($local['time']) ?>" data-scan-clock<?= $detected ? '' : ' data-manual-clock' ?>>
                    </div>
                    <div class="col-md-5 d-flex align-items-end"><span class="text-body-secondary pb-2"><?= $e($timezone) ?></span></div>
                </div>
                <?php foreach ($summary['conflicts'] ?? [] as $conflict): ?>
                    <fieldset class="mb-2">
                        <legend class="fs-6"><?= $e($t('import.conflict')) ?> <?= $e((string) ($conflict['hostname'] ?: $conflict['address'])) ?></legend>
                        <?php foreach ($conflict['candidates'] as $candidate): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="resolution[<?= $e($id) ?>][<?= $e((string) $conflict['key']) ?>]" value="existing:<?= $e((string) $candidate['id']) ?>" id="c-<?= $e($id) ?>-<?= $e((string) $conflict['key']) ?>-<?= $e((string) $candidate['id']) ?>">
                                <label class="form-check-label" for="c-<?= $e($id) ?>-<?= $e((string) $conflict['key']) ?>-<?= $e((string) $candidate['id']) ?>"><?= $e($t('import.use_existing')) ?>: <?= $e((string) $candidate['label']) ?></label>
                            </div>
                        <?php endforeach; ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="resolution[<?= $e($id) ?>][<?= $e((string) $conflict['key']) ?>]" value="new" id="n-<?= $e($id) ?>-<?= $e((string) $conflict['key']) ?>">
                            <label class="form-check-label" for="n-<?= $e($id) ?>-<?= $e((string) $conflict['key']) ?>"><?= $e($t('import.create_new')) ?></label>
                        </div>
                    </fieldset>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
        <button class="btn btn-primary" type="submit"><?= $e($t('import.accept')) ?></button>
    </form>
</div>
