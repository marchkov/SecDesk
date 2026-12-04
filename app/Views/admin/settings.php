<?php

declare(strict_types=1);

use SecDesk\Support\Theme;

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var array<string, string> $settings */
$currentTheme = Theme::normalize($settings['app.theme'] ?? null);
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('settings.title')) ?></h1>
    <?php if (!empty($flash)): ?>
        <div class="alert alert-success"><?= $e((string) $flash) ?></div>
    <?php endif; ?>
    <?php if (!empty($flashError)): ?>
        <div class="alert alert-danger"><?= $e((string) $flashError) ?></div>
    <?php endif; ?>
    <form method="post" action="/admin/settings" class="mt-3">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="mb-3">
            <label class="form-label"><?= $e($t('settings.locale')) ?></label>
            <select class="form-select" name="locale">
                <option value="cs" <?= ($settings['app.locale'] ?? 'cs') === 'cs' ? 'selected' : '' ?>>Čeština</option>
                <option value="en" <?= ($settings['app.locale'] ?? '') === 'en' ? 'selected' : '' ?>>English</option>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label"><?= $e($t('settings.theme')) ?></label>
            <select class="form-select" name="theme" data-theme-select>
                <option value="dark" <?= $currentTheme === 'dark' ? 'selected' : '' ?>><?= $e($t('theme.dark')) ?></option>
                <option value="light" <?= $currentTheme === 'light' ? 'selected' : '' ?>><?= $e($t('theme.light')) ?></option>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label"><?= $e($t('settings.timezone')) ?></label>
            <input class="form-control" name="timezone" value="<?= $e($settings['app.timezone'] ?? 'Europe/Prague') ?>">
        </div>
        <h2 class="h5"><?= $e($t('settings.import')) ?></h2>
        <div class="row g-3">
            <div class="col-md-4"><label class="form-label"><?= $e($t('settings.max_files')) ?></label><input class="form-control" name="max_files" value="<?= $e($settings['import.max_files'] ?? '100') ?>"></div>
            <div class="col-md-4"><label class="form-label"><?= $e($t('settings.max_file_bytes')) ?></label><input class="form-control" name="max_file_bytes" value="<?= $e($settings['import.max_file_bytes'] ?? '33554432') ?>"></div>
            <div class="col-md-4"><label class="form-label"><?= $e($t('settings.max_rows')) ?></label><input class="form-control" name="max_rows" value="<?= $e($settings['import.max_rows'] ?? '200000') ?>"></div>
            <div class="col-md-4"><label class="form-label"><?= $e($t('settings.max_hosts')) ?></label><input class="form-control" name="max_hosts" value="<?= $e($settings['import.max_hosts'] ?? '20000') ?>"></div>
            <div class="col-md-4"><label class="form-label"><?= $e($t('settings.preview_ttl')) ?></label><input class="form-control" name="preview_ttl_seconds" value="<?= $e($settings['import.preview_ttl_seconds'] ?? '3600') ?>"></div>
        </div>
        <p class="text-body-secondary mt-2"><?= $e($t('settings.import_help')) ?></p>
        <button class="btn btn-primary" type="submit"><?= $e($t('common.save')) ?></button>
    </form>
</div>
