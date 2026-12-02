<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
$theme = \SecDesk\Support\Theme::normalize(isset($theme) ? (string) $theme : null);
$csrfValue = $csrf ?? '';
?>
<form method="post" action="/preferences/theme" class="m-0" data-theme-form>
    <input type="hidden" name="_csrf" value="<?= $e((string) $csrfValue) ?>">
    <label class="visually-hidden" for="sd-theme-select"><?= $e($t('settings.theme')) ?></label>
    <select id="sd-theme-select" class="form-select form-select-sm sd-theme-switch" name="theme" data-theme-select>
        <option value="dark" <?= $theme === 'dark' ? 'selected' : '' ?>><?= $e($t('theme.dark')) ?></option>
        <option value="light" <?= $theme === 'light' ? 'selected' : '' ?>><?= $e($t('theme.light')) ?></option>
    </select>
</form>
