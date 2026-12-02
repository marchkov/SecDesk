<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
?>
<div class="sd-card sd-auth">
    <h1 class="h3 mb-3"><?= $e($t('auth.login_title')) ?></h1>
    <?php if (!empty($error)): ?>
        <div class="alert alert-danger"><?= $e((string) $error) ?></div>
    <?php endif; ?>
    <form method="post" action="/login" autocomplete="off">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="mb-3">
            <label class="form-label" for="username"><?= $e($t('auth.username')) ?></label>
            <input class="form-control" id="username" name="username" required maxlength="64">
        </div>
        <div class="mb-3">
            <label class="form-label" for="password"><?= $e($t('auth.password')) ?></label>
            <input class="form-control" id="password" name="password" type="password" required minlength="12">
        </div>
        <button class="btn btn-primary w-100" type="submit"><?= $e($t('auth.login_button')) ?></button>
    </form>
</div>
