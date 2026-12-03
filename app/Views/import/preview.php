<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var string $token */
/** @var list<array<string, mixed>> $files */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('import.title')) ?></h1>
    <p><?= $e($t('import.help')) ?></p>
    <?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e((string) $error) ?></div><?php endif; ?>
    <form method="post" action="/import/<?= $e($token) ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf ?? '') ?>">
        <input type="hidden" name="retain_original" value="0">
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="retain_original" value="1" id="retain" checked>
            <label class="form-check-label" for="retain"><?= $e($t('import.retain')) ?></label>
        </div>
        <?php foreach ($files as $file): ?>
            <?php $summary = is_array($file['summary'] ?? null) ? $file['summary'] : []; ?>
            <?php $id = (string) $file['id']; ?>
            <?php $suggested = (string) (($summary['networks'][0]['label'] ?? '') ?: $file['original_filename']); ?>
            <section class="border rounded p-3 mb-3">
                <h2 class="h5"><?= $e((string) $file['original_filename']) ?></h2>
                <p class="mb-2"><?= $e($t('import.rows')) ?> <?= $e((string) ($summary['row_count'] ?? 0)) ?> · <?= $e($t('import.hosts')) ?> <?= $e((string) ($summary['host_count'] ?? 0)) ?></p>
                <?php if (!empty($summary['warnings'])): ?>
                    <p><?= $e($t('import.warnings')) ?>: <?= $e(implode(', ', $summary['warnings'])) ?></p>
                <?php endif; ?>
                <div class="mb-2">
                    <label class="form-label"><?= $e($t('import.network')) ?></label>
                    <input class="form-control" name="network_label[<?= $e($id) ?>]" value="<?= $e($suggested) ?>">
                </div>
                <div class="mb-2">
                    <label class="form-label"><?= $e($t('import.scan_name')) ?></label>
                    <input class="form-control" name="scan_name[<?= $e($id) ?>]" value="<?= $e((string) ($summary['scan_name'] ?? '')) ?>">
                </div>
                <div class="mb-2">
                    <label class="form-label"><?= $e($t('import.scan_time')) ?></label>
                    <input class="form-control" name="scan_started_at[<?= $e($id) ?>]" value="<?= $e((string) ($summary['scan_started_at'] ?? '')) ?>" placeholder="YYYY-MM-DD HH:MM:SS">
                </div>
                <?php if (in_array('missing_scan_time', $summary['warnings'] ?? [], true)): ?>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="confirm_missing_time[<?= $e($id) ?>]" value="1" id="time-<?= $e($id) ?>">
                        <label class="form-check-label" for="time-<?= $e($id) ?>"><?= $e($t('import.confirm_time')) ?></label>
                    </div>
                <?php endif; ?>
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
