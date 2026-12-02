<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
$theme = $theme ?? 'light';
$locale = $locale ?? 'cs';
?>
<!DOCTYPE html>
<html lang="<?= $e($locale) ?>" data-theme="<?= $e($theme) ?>" data-bs-theme="<?= $e($theme === 'dark' ? 'dark' : 'light') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title ?? $t('auth.login_title')) ?></title>
    <link rel="stylesheet" href="/assets/vendor/bootstrap/css/bootstrap.min.css">
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
<main class="sd-shell">
    <?= $content ?>
</main>
<script src="/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
</body>
</html>
