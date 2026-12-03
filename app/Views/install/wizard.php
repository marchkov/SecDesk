<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var int $step */
/** @var array<string, mixed> $state */
/** @var list<string> $errors */
/** @var list<array{id:string,ok:bool,label:string}> $requirements */
/** @var list<array{path:string,ok:bool}> $permissions */
/** @var bool $transport_blocked */
$transportBlocked = !empty($transport_blocked);
$labels = [
    1 => $t('install.welcome'),
    2 => $t('install.requirements'),
    3 => $t('install.permissions'),
    4 => $t('install.database'),
    5 => $t('install.db_config'),
    6 => $t('install.admin'),
    7 => $t('install.app'),
    8 => $t('install.summary'),
];
?>
<div class="sd-card">
    <?php if ($transportBlocked): ?>
        <p class="text-muted"><?= $e($t('install.title')) ?></p>
    <?php else: ?>
        <p class="text-muted"><?= $e($labels[$step] ?? '') ?> (<?= (int) $step ?>/8)</p>
    <?php endif; ?>
    <?php foreach ($errors as $error): ?>
        <div class="alert alert-danger"><?= $e($error) ?></div>
    <?php endforeach; ?>

    <?php if ($transportBlocked): ?>
        <p class="mb-0">Enable HTTPS for this host, or set <code>SECDESK_ALLOW_INSECURE_INSTALL=1</code> only for isolated local development.</p>
    <?php else: ?>
    <form method="post" action="/install" autocomplete="off">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

        <?php if ($step === 1): ?>
            <p><?= $e($t('install.token_help')) ?></p>
            <label class="form-label" for="setup_token"><?= $e($t('install.token')) ?></label>
            <input class="form-control" id="setup_token" name="setup_token" required>
        <?php elseif ($step === 2): ?>
            <ul class="list-group mb-3">
                <?php foreach ($requirements as $check): ?>
                    <li class="list-group-item d-flex justify-content-between">
                        <span><?= $e($check['label']) ?></span>
                        <span><?= $check['ok'] ? 'OK' : 'FAIL' ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php elseif ($step === 3): ?>
            <ul class="list-group mb-3">
                <?php foreach ($permissions as $check): ?>
                    <li class="list-group-item d-flex justify-content-between">
                        <code><?= $e($check['path']) ?></code>
                        <span><?= $check['ok'] ? 'OK' : 'FAIL' ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php elseif ($step === 4): ?>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="driver" id="driver_sqlite" value="sqlite" checked>
                <label class="form-check-label" for="driver_sqlite"><?= $e($t('install.sqlite')) ?></label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="driver" id="driver_mariadb" value="mariadb">
                <label class="form-check-label" for="driver_mariadb"><?= $e($t('install.mariadb')) ?></label>
            </div>
        <?php elseif ($step === 5): ?>
            <?php $driver = (string) (($state['database']['driver'] ?? 'sqlite')); ?>
            <?php if ($driver === 'sqlite'): ?>
                <label class="form-label" for="sqlite_path">SQLite path</label>
                <input class="form-control" id="sqlite_path" name="sqlite_path"
                       value="<?= $e(dirname(__DIR__, 3) . '/storage/database/secdesk.sqlite') ?>">
            <?php else: ?>
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label">Host</label><input class="form-control" name="host" value="127.0.0.1" required></div>
                    <div class="col-md-3"><label class="form-label">Port</label><input class="form-control" name="port" value="3306" required></div>
                    <div class="col-md-3"><label class="form-label">Database</label><input class="form-control" name="database" required></div>
                    <div class="col-md-6"><label class="form-label">Username</label><input class="form-control" name="username" required></div>
                    <div class="col-md-6"><label class="form-label">Password</label><input class="form-control" type="password" name="password"></div>
                    <div class="col-md-12"><label class="form-label">TLS CA path (optional)</label><input class="form-control" name="ssl_ca"></div>
                </div>
            <?php endif; ?>
        <?php elseif ($step === 6): ?>
            <div class="mb-3"><label class="form-label"><?= $e($t('users.username')) ?></label><input class="form-control" name="username" required maxlength="64"></div>
            <div class="mb-3"><label class="form-label"><?= $e($t('users.display_name')) ?></label><input class="form-control" name="display_name" required maxlength="191"></div>
            <div class="mb-3"><label class="form-label"><?= $e($t('users.password')) ?></label><input class="form-control" type="password" name="password" required minlength="12"></div>
            <div class="mb-3"><label class="form-label"><?= $e($t('profile.confirm_password')) ?></label><input class="form-control" type="password" name="password_confirm" required minlength="12"></div>
        <?php elseif ($step === 7): ?>
            <div class="mb-3">
                <label class="form-label"><?= $e($t('settings.locale')) ?></label>
                <select class="form-select" name="locale">
                    <option value="cs" selected>Čeština</option>
                    <option value="en">English</option>
                </select>
            </div>
            <div class="mb-3">
                <label class="form-label"><?= $e($t('settings.timezone')) ?></label>
                <input class="form-control" name="timezone" value="Europe/Prague">
            </div>
            <div class="mb-3">
                <label class="form-label"><?= $e($t('settings.theme')) ?></label>
                <select class="form-select" name="theme">
                    <option value="dark" selected><?= $e($t('theme.dark')) ?></option>
                    <option value="light"><?= $e($t('theme.light')) ?></option>
                </select>
            </div>
            <div class="mb-3"><label class="form-label">Application URL</label><input class="form-control" name="url" placeholder="https://secdesk.example.local"></div>
        <?php else: ?>
            <p>Driver: <strong><?= $e((string) (($state['database']['driver'] ?? ''))) ?></strong></p>
            <p>Admin: <strong><?= $e((string) (($state['admin']['username'] ?? ''))) ?></strong></p>
            <p>Locale: <strong><?= $e((string) (($state['app']['locale'] ?? ''))) ?></strong></p>
        <?php endif; ?>

        <div class="d-flex gap-2 mt-4">
            <?php if ($step > 1): ?>
                <button class="btn btn-outline-secondary" type="submit" name="direction" value="back"><?= $e($t('install.back')) ?></button>
            <?php endif; ?>
            <button class="btn btn-primary" type="submit" name="direction" value="next">
                <?= $e($step === 8 ? $t('install.finish') : $t('install.next')) ?>
            </button>
        </div>
    </form>
    <?php endif; ?>
</div>
