<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var array<string, mixed> $user */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('profile.title')) ?></h1>
    <p><?= $e((string) $user['display_name']) ?> (<?= $e((string) $user['username']) ?>)</p>
    <?php if (!empty($flash)): ?><div class="alert alert-success"><?= $e((string) $flash) ?></div><?php endif; ?>
    <?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e((string) $error) ?></div><?php endif; ?>
    <h2 class="h5 mt-4"><?= $e($t('profile.change_password')) ?></h2>
    <form method="post" action="/profile/password" class="mt-3" autocomplete="off">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="mb-3">
            <label class="form-label"><?= $e($t('profile.current_password')) ?></label>
            <input class="form-control" type="password" name="current_password" required>
        </div>
        <div class="mb-3">
            <label class="form-label"><?= $e($t('profile.new_password')) ?></label>
            <input class="form-control" type="password" name="new_password" required minlength="12">
        </div>
        <div class="mb-3">
            <label class="form-label"><?= $e($t('profile.confirm_password')) ?></label>
            <input class="form-control" type="password" name="confirm_password" required minlength="12">
        </div>
        <button class="btn btn-primary" type="submit"><?= $e($t('common.save')) ?></button>
    </form>
</div>
