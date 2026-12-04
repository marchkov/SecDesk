<?php

declare(strict_types=1);

use SecDesk\Support\Icon;

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var array{files:int,bytes:int,rows:int,hosts:int,ttl:int} $limits */
$limits = is_array($limits ?? null) ? $limits : ['files' => 100, 'bytes' => 33554432, 'rows' => 200000, 'hosts' => 20000, 'ttl' => 3600];
$bytes = static function (int $value): string {
    if ($value >= 1048576) {
        return (string) round($value / 1048576, 1) . ' MB';
    }

    return (string) max(1, (int) ceil($value / 1024)) . ' KB';
};
?>
<div class="sd-card">
    <h1 class="h3"><?= Icon::render('upload') ?><?= $e($t('import.title')) ?></h1>
    <p><?= $e($t('import.help')) ?></p>
    <?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e((string) $error) ?></div><?php endif; ?>
    <form method="post" action="/import" enctype="multipart/form-data" data-dropzone data-max-files="<?= $e((string) $limits['files']) ?>" data-max-bytes="<?= $e((string) $limits['bytes']) ?>" data-msg-count="<?= $e($t('import.client.count')) ?>" data-msg-size="<?= $e($t('import.client.size')) ?>" data-label-selected="<?= $e($t('import.selected')) ?>" data-label-ready="<?= $e($t('import.ready')) ?>" data-label-skipped="<?= $e($t('import.skipped_files')) ?>" data-label-skipped-list="<?= $e($t('import.skipped_list')) ?>" data-label-size="<?= $e($t('import.total_size')) ?>" data-label-remove="<?= $e($t('import.remove')) ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf ?? '') ?>">
        <input type="hidden" name="selected_count" value="0" data-selected-count>
        <div class="sd-drop" data-drop-target tabindex="0">
            <div class="sd-drop-title"><?= $e($t('import.drop_title')) ?></div>
            <p class="mb-2"><?= $e($t('import.drop_help')) ?></p>
            <label class="btn btn-outline-primary" for="csvs"><?= Icon::render('upload') ?><?= $e($t('import.choose')) ?></label>
            <input class="visually-hidden" id="csvs" type="file" name="csvs[]" multiple>
            <p class="text-body-secondary mt-3 mb-0"><?= $e($t('import.limits', [
                'files' => (string) $limits['files'],
                'size' => $bytes((int) $limits['bytes']),
                'rows' => number_format((int) $limits['rows']),
                'hosts' => number_format((int) $limits['hosts']),
            ])) ?></p>
        </div>
        <div class="alert alert-danger d-none mt-3" data-drop-error></div>
        <div class="mt-3" data-file-list></div>
        <button class="btn btn-outline-secondary mt-3 d-none" type="button" data-clear-files><?= $e($t('import.clear')) ?></button>
        <button class="btn btn-primary mt-3" type="submit" data-preview-button disabled><?= $e($t('import.upload')) ?></button>
    </form>
</div>
