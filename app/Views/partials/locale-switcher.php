<?php

declare(strict_types=1);

use SecDesk\Support\Locale;

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
$locale = Locale::normalize(isset($locale) ? (string) $locale : null);
$csrfValue = $csrf ?? '';
?>
<form method="post" action="/preferences/locale" class="m-0" data-locale-form>
    <input type="hidden" name="_csrf" value="<?= $e((string) $csrfValue) ?>">
    <label class="visually-hidden" for="sd-locale-select"><?= $e($t('settings.locale')) ?></label>
    <select id="sd-locale-select" class="form-select form-select-sm sd-theme-switch" name="locale" data-locale-select>
        <option value="cs" <?= $locale === 'cs' ? 'selected' : '' ?>>CS</option>
        <option value="en" <?= $locale === 'en' ? 'selected' : '' ?>>EN</option>
    </select>
</form>
