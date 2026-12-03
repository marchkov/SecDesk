<?php

declare(strict_types=1);

use SecDesk\Support\Locale;
use SecDesk\Support\Theme;

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var array<string, mixed>|null $authUser */
$theme = Theme::normalize(isset($theme) ? (string) $theme : null);
$locale = Locale::normalize(isset($locale) ? (string) $locale : null);
$role = is_array($authUser) ? (string) ($authUser['role'] ?? '') : '';
$isAdmin = $role === 'admin';
$canReadFindings = $role === 'admin' || $role === 'technician' || $role === 'viewer';
$canImport = $role === 'admin' || $role === 'technician';
$themeLocked = is_array($authUser);
?>
<!DOCTYPE html>
<html lang="<?= $e($locale) ?>" data-bs-theme="<?= $e($theme) ?>"<?= $themeLocked ? ' data-theme-locked="1"' : '' ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title ?? $t('app.name')) ?> · SecDesk</title>
    <script src="<?= $e(Theme::bootScriptPath()) ?>"></script>
    <link rel="stylesheet" href="/assets/vendor/bootstrap/css/bootstrap.min.css">
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
<nav class="navbar navbar-expand-lg bg-body-tertiary border-bottom mb-4">
    <div class="container">
        <a class="navbar-brand" href="/dashboard"><?= $e($t('app.name')) ?></a>
        <div class="navbar-nav me-auto">
            <a class="nav-link" href="/dashboard"><?= $e($t('nav.dashboard')) ?></a>
            <?php if ($canReadFindings): ?>
                <a class="nav-link" href="/networks"><?= $e($t('nav.networks')) ?></a>
                <a class="nav-link" href="/hosts"><?= $e($t('nav.hosts')) ?></a>
                <a class="nav-link" href="/vulnerabilities"><?= $e($t('nav.vulnerabilities')) ?></a>
                <a class="nav-link" href="/scans"><?= $e($t('nav.scans')) ?></a>
            <?php endif; ?>
            <?php if ($canImport): ?>
                <a class="nav-link" href="/import"><?= $e($t('nav.import')) ?></a>
            <?php endif; ?>
            <?php if ($isAdmin): ?>
                <a class="nav-link" href="/admin/users"><?= $e($t('nav.users')) ?></a>
                <a class="nav-link" href="/admin/settings"><?= $e($t('nav.settings')) ?></a>
                <a class="nav-link" href="/admin/database"><?= $e($t('nav.database')) ?></a>
                <a class="nav-link" href="/admin/updates"><?= $e($t('nav.updates')) ?></a>
                <a class="nav-link" href="/admin/audit"><?= $e($t('nav.audit')) ?></a>
            <?php endif; ?>
        </div>
        <div class="d-flex align-items-center gap-3">
            <?php require __DIR__ . '/../partials/locale-switcher.php'; ?>
            <?php require __DIR__ . '/../partials/theme-switcher.php'; ?>
            <a class="nav-link" href="/profile"><?= $e($t('nav.profile')) ?></a>
            <form method="post" action="/logout" class="m-0">
                <input type="hidden" name="_csrf" value="<?= $e($csrf ?? '') ?>">
                <button class="btn btn-sm btn-outline-secondary" type="submit"><?= $e($t('nav.logout')) ?></button>
            </form>
        </div>
    </div>
</nav>
<main class="sd-shell">
    <?= $content ?>
</main>
<script src="/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="/assets/js/app.js"></script>
</body>
</html>
