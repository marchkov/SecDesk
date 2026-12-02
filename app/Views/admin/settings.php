<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var array<string, string> $settings */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('settings.title')) ?></h1>
    <?php if (!empty($flash)): ?><div class="alert alert-success"><?= $e((string) $flash) ?></div><?php endif; ?>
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
                <option value="light" <?= ($settings['app.theme'] ?? 'light') === 'light' ? 'selected' : '' ?>><?= $e($t('theme.light')) ?></option>
                <option value="dark" <?= ($settings['app.theme'] ?? '') === 'dark' ? 'selected' : '' ?>><?= $e($t('theme.dark')) ?></option>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label"><?= $e($t('settings.timezone')) ?></label>
            <input class="form-control" name="timezone" value="<?= $e($settings['app.timezone'] ?? 'UTC') ?>">
        </div>
        <button class="btn btn-primary" type="submit"><?= $e($t('common.save')) ?></button>
    </form>
</div>
