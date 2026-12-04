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
$timeStatus = static function (array $summary): string {
    $status = $summary['time_status'] ?? '';
    if (is_string($status) && in_array($status, ['detected', 'derived', 'missing', 'conflict'], true)) {
        return $status;
    }
    $warnings = is_array($summary['warnings'] ?? null) ? $summary['warnings'] : [];
    if (in_array('conflicting_scan_time', $warnings, true)) {
        return 'conflict';
    }

    return ($summary['scan_started_at'] ?? '') !== '' ? 'detected' : 'missing';
};
$needsShared = false;
foreach ($files as $file) {
    $summary = is_array($file['summary'] ?? null) ? $file['summary'] : [];
    if ($timeStatus($summary) === 'missing') {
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
            <?php $status = $timeStatus($summary); ?>
            <?php $shownUtc = is_string($summary['scan_started_at'] ?? null) && $summary['scan_started_at'] !== '' ? $summary['scan_started_at'] : null; ?>
            <?php $local = AppTime::fromUtc($shownUtc, $timezone); ?>
            <?php $automatic = $status === 'detected' || $status === 'derived'; ?>
            <section class="border rounded p-3 mb-3" data-file-card data-time-status="<?= $e($status) ?>" data-detected="<?= $automatic ? '1' : '0' ?>" data-manual-label="<?= $e($t('import.time_manual')) ?>">
                <h2 class="h5"><?= $e((string) $file['original_filename']) ?></h2>
                <p class="mb-2"><?= $e($t('import.rows')) ?> <?= $e((string) ($summary['row_count'] ?? 0)) ?> · <?= $e($t('import.hosts')) ?> <?= $e((string) ($summary['host_count'] ?? 0)) ?></p>
                <p class="mb-2"><span class="badge text-bg-secondary"><?= $e($t('import.time_' . $status)) ?></span></p>
                <?php if ($status === 'detected'): ?>
                    <p><?= $e($t('import.detected_time')) ?> <strong><?= $e($local['date'] . ' ' . $local['time']) ?></strong> <span class="text-body-secondary">(<?= $e($timezone) ?>)</span></p>
                    <p class="text-body-secondary"><?= $e($t('import.scan_not_import', ['utc' => (string) $summary['scan_started_at']])) ?></p>
                <?php elseif ($status === 'derived'): ?>
                    <p><?= $e($t('import.derived_time')) ?> <strong><?= $e($local['date'] . ' ' . $local['time']) ?></strong> <span class="text-body-secondary">(<?= $e($timezone) ?>)</span></p>
                    <p class="text-body-secondary"><?= $e($t('import.scan_not_import', ['utc' => (string) $summary['scan_started_at']])) ?></p>
                <?php elseif ($status === 'conflict'): ?>
                    <?php $earliest = AppTime::fromUtc(is_string($summary['time_earliest'] ?? null) ? $summary['time_earliest'] : null, $timezone); ?>
                    <?php $latest = AppTime::fromUtc(is_string($summary['time_latest'] ?? null) ? $summary['time_latest'] : null, $timezone); ?>
                    <div class="alert alert-warning"><?= $e($t('import.conflict_time')) ?></div>
                    <?php if (is_array($summary['time_candidates'] ?? null) && $summary['time_candidates'] !== []): ?>
                        <ul class="mb-2">
                            <?php foreach ($summary['time_candidates'] as $candidate): ?>
                                <?php if (!is_array($candidate)) { continue; } ?>
                                <?php $candidateLocal = AppTime::fromUtc(is_string($candidate['utc'] ?? null) ? $candidate['utc'] : null, $timezone); ?>
                                <li><?= $e((string) ($candidate['raw'] ?? '')) ?><?php if ($candidateLocal['date'] !== ''): ?> — <?= $e($candidateLocal['date'] . ' ' . $candidateLocal['time']) ?> <?= $e($timezone) ?><?php else: ?> — <?= $e($t('import.time_unrecognized')) ?><?php endif; ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($earliest['date'] !== ''): ?>
                        <p><?= $e($t('import.time_suggest_earliest')) ?> <strong><?= $e($earliest['date'] . ' ' . $earliest['time']) ?></strong></p>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="time_choice[<?= $e($id) ?>]" value="earliest" id="earliest-<?= $e($id) ?>" data-time-choice>
                            <label class="form-check-label" for="earliest-<?= $e($id) ?>"><?= $e($t('import.time_use_earliest')) ?> (<?= $e($earliest['date'] . ' ' . $earliest['time']) ?>)</label>
                        </div>
                    <?php endif; ?>
                    <?php if ($latest['date'] !== '' && $latest !== $earliest): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="time_choice[<?= $e($id) ?>]" value="latest" id="latest-<?= $e($id) ?>" data-time-choice>
                            <label class="form-check-label" for="latest-<?= $e($id) ?>"><?= $e($t('import.time_use_latest')) ?> (<?= $e($latest['date'] . ' ' . $latest['time']) ?>)</label>
                        </div>
                    <?php endif; ?>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="time_choice[<?= $e($id) ?>]" value="manual" id="manual-<?= $e($id) ?>" data-time-choice>
                        <label class="form-check-label" for="manual-<?= $e($id) ?>"><?= $e($t('import.time_use_manual')) ?></label>
                    </div>
                <?php else: ?>
                    <p class="text-body-secondary"><?= $e($t('import.missing_time_help')) ?></p>
                    <?php if (is_array($summary['time_unrecognized'] ?? null) && $summary['time_unrecognized'] !== []): ?>
                        <p class="text-body-secondary"><?= $e($t('import.time_unrecognized')) ?>: <?= $e(implode('; ', array_map(static fn ($value): string => (string) $value, $summary['time_unrecognized']))) ?></p>
                    <?php endif; ?>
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
                        <input class="form-control" type="date" name="scan_date[<?= $e($id) ?>]" value="<?= $e($automatic ? $local['date'] : '') ?>" data-scan-date<?= $automatic ? '' : ' data-manual-date' ?>>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?= $e($t('import.scan_clock')) ?></label>
                        <input class="form-control" type="time" name="scan_clock[<?= $e($id) ?>]" value="<?= $e($automatic ? $local['time'] : '') ?>" data-scan-clock<?= $automatic ? '' : ' data-manual-clock' ?>>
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
