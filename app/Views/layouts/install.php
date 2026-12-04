<?php

declare(strict_types=1);

use SecDesk\Support\Theme;

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
$theme = Theme::normalize(isset($theme) ? (string) $theme : null);
?>
<!DOCTYPE html>
<html lang="cs" data-bs-theme="<?= $e($theme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title ?? $t('install.title')) ?></title>
    <script src="<?= $e(Theme::bootScriptPath()) ?>"></script>
    <link rel="stylesheet" href="/assets/vendor/bootstrap/css/bootstrap.min.css">
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
<header class="sd-shell sd-narrow pb-0">
    <div class="d-flex justify-content-end">
        <?php require __DIR__ . '/../partials/theme-switcher.php'; ?>
    </div>
</header>
<main class="sd-shell sd-narrow">
    <h1 class="mb-4"><?= $e($t('install.title')) ?></h1>
    <?= $content ?>
</main>
<script src="/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="/assets/js/app.js"></script>
</body>
</html>
