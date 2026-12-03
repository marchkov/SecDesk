<?php

declare(strict_types=1);

use SecDesk\Support\Icon;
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
$navPath = isset($navPath) ? (string) $navPath : '/';
$sectionActive = static function (string $prefix) use ($navPath): bool {
    if ($prefix === '/dashboard') {
        return $navPath === '/' || $navPath === '/dashboard' || str_starts_with($navPath, '/dashboard/');
    }
    return $navPath === $prefix || str_starts_with($navPath, $prefix . '/');
};
$navClass = static function (string $prefix) use ($sectionActive): string {
    return $sectionActive($prefix) ? ' active' : '';
};
$adminActive = $sectionActive('/admin/users')
    || $sectionActive('/admin/settings')
    || $sectionActive('/admin/database')
    || $sectionActive('/admin/updates')
    || $sectionActive('/admin/audit');
$userLabel = $t('nav.account');
if (is_array($authUser)) {
    $candidate = trim((string) ($authUser['display_name'] ?? ''));
    if ($candidate === '') {
        $candidate = trim((string) ($authUser['username'] ?? ''));
    }
    if ($candidate !== '') {
        $userLabel = $candidate;
    }
}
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
<nav class="navbar navbar-expand-lg sticky-top bg-body-tertiary border-bottom mb-4">
    <div class="sd-navbar">
        <a class="navbar-brand" href="/dashboard"><?= Icon::render('shield-check') ?><?= $e($t('app.name')) ?></a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#sd-nav" aria-controls="sd-nav" aria-expanded="false" aria-label="<?= $e($t('nav.menu')) ?>">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="sd-nav">
            <ul class="navbar-nav me-auto">
                <li class="nav-item">
                    <a class="nav-link<?= $navClass('/dashboard') ?>" href="/dashboard"<?= $sectionActive('/dashboard') ? ' aria-current="page"' : '' ?>><?= Icon::render('layout-dashboard') ?><?= $e($t('nav.dashboard')) ?></a>
                </li>
                <?php if ($canReadFindings): ?>
                    <li class="nav-item"><a class="nav-link<?= $navClass('/networks') ?>" href="/networks"<?= $sectionActive('/networks') ? ' aria-current="page"' : '' ?>><?= Icon::render('network') ?><?= $e($t('nav.networks')) ?></a></li>
                    <li class="nav-item"><a class="nav-link<?= $navClass('/hosts') ?>" href="/hosts"<?= $sectionActive('/hosts') ? ' aria-current="page"' : '' ?>><?= Icon::render('server') ?><?= $e($t('nav.hosts')) ?></a></li>
                    <li class="nav-item"><a class="nav-link<?= $navClass('/vulnerabilities') ?>" href="/vulnerabilities"<?= $sectionActive('/vulnerabilities') ? ' aria-current="page"' : '' ?>><?= Icon::render('shield-alert') ?><?= $e($t('nav.vulnerabilities')) ?></a></li>
                    <li class="nav-item"><a class="nav-link<?= $navClass('/scans') ?>" href="/scans"<?= $sectionActive('/scans') ? ' aria-current="page"' : '' ?>><?= Icon::render('scan-line') ?><?= $e($t('nav.scans')) ?></a></li>
                <?php endif; ?>
                <?php if ($canImport): ?>
                    <li class="nav-item"><a class="nav-link<?= $navClass('/import') ?>" href="/import"<?= $sectionActive('/import') ? ' aria-current="page"' : '' ?>><?= Icon::render('upload') ?><?= $e($t('nav.import')) ?></a></li>
                <?php endif; ?>
            </ul>
            <ul class="navbar-nav align-items-lg-center">
                <li class="nav-item d-flex align-items-center px-lg-2 py-1"><?php require __DIR__ . '/../partials/locale-switcher.php'; ?></li>
                <li class="nav-item d-flex align-items-center px-lg-2 py-1"><?php require __DIR__ . '/../partials/theme-switcher.php'; ?></li>
                <?php if ($isAdmin): ?>
                    <li class="nav-item dropdown">
                        <button class="nav-link dropdown-toggle<?= $adminActive ? ' active' : '' ?>" type="button" data-bs-toggle="dropdown" aria-expanded="false"><?= Icon::render('settings') ?><?= $e($t('nav.admin')) ?></button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><a class="dropdown-item<?= $navClass('/admin/users') ?>" href="/admin/users"><?= $e($t('nav.users')) ?></a></li>
                            <li><a class="dropdown-item<?= $navClass('/admin/settings') ?>" href="/admin/settings"><?= $e($t('nav.settings')) ?></a></li>
                            <li><a class="dropdown-item<?= $navClass('/admin/database') ?>" href="/admin/database"><?= $e($t('nav.database')) ?></a></li>
                            <li><a class="dropdown-item<?= $navClass('/admin/updates') ?>" href="/admin/updates"><?= $e($t('nav.updates')) ?></a></li>
                            <li><a class="dropdown-item<?= $navClass('/admin/audit') ?>" href="/admin/audit"><?= $e($t('nav.audit')) ?></a></li>
                        </ul>
                    </li>
                <?php endif; ?>
                <li class="nav-item dropdown">
                    <button class="nav-link dropdown-toggle<?= $sectionActive('/profile') ? ' active' : '' ?>" type="button" data-bs-toggle="dropdown" aria-expanded="false"><?= Icon::render('circle-user-round') ?><?= $e($userLabel) ?></button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item<?= $navClass('/profile') ?>" href="/profile"><?= $e($t('nav.profile')) ?></a></li>
                        <li>
                            <form method="post" action="/logout" class="m-0">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf ?? '') ?>">
                                <button class="dropdown-item" type="submit"><?= $e($t('nav.logout')) ?></button>
                            </form>
                        </li>
                    </ul>
                </li>
            </ul>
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
