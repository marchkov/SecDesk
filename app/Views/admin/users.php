<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var list<array<string, mixed>> $users */
/** @var list<string> $roles */
?>
<div class="sd-card mb-4">
    <h1 class="h3"><?= $e($t('users.title')) ?></h1>
    <?php if (!empty($flash)): ?><div class="alert alert-success"><?= $e((string) $flash) ?></div><?php endif; ?>
    <?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e((string) $error) ?></div><?php endif; ?>
</div>

<div class="sd-card mb-4">
    <h2 class="h5"><?= $e($t('users.create')) ?></h2>
    <form method="post" action="/admin/users" class="row g-3">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="col-md-3"><input class="form-control" name="username" placeholder="<?= $e($t('users.username')) ?>" required></div>
        <div class="col-md-3"><input class="form-control" name="display_name" placeholder="<?= $e($t('users.display_name')) ?>" required></div>
        <div class="col-md-2">
            <select class="form-select" name="role">
                <?php foreach ($roles as $role): ?>
                    <option value="<?= $e($role) ?>"><?= $e($t('role.' . $role)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2"><input class="form-control" type="password" name="password" placeholder="<?= $e($t('users.password')) ?>" required minlength="12"></div>
        <div class="col-md-2"><button class="btn btn-primary w-100" type="submit"><?= $e($t('users.create')) ?></button></div>
    </form>
</div>

<div class="sd-card">
    <div class="table-responsive">
        <table class="table table-striped table-hover align-middle sd-table">
            <thead>
            <tr>
                <th><?= $e($t('users.username')) ?></th>
                <th><?= $e($t('users.display_name')) ?></th>
                <th><?= $e($t('users.role')) ?></th>
                <th><?= $e($t('common.actions')) ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $user): ?>
                <tr>
                    <td><?= $e((string) $user['username']) ?></td>
                    <td colspan="3">
                        <form method="post" action="/admin/users/<?= (int) $user['id'] ?>" class="row g-2">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <div class="col-md-3"><input class="form-control" name="display_name" value="<?= $e((string) $user['display_name']) ?>"></div>
                            <div class="col-md-2">
                                <select class="form-select" name="role">
                                    <?php foreach ($roles as $role): ?>
                                        <option value="<?= $e($role) ?>" <?= $user['role'] === $role ? 'selected' : '' ?>><?= $e($t('role.' . $role)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <select class="form-select" name="is_active">
                                    <option value="1" <?= (int) $user['is_active'] === 1 ? 'selected' : '' ?>><?= $e($t('users.active')) ?></option>
                                    <option value="0" <?= (int) $user['is_active'] === 0 ? 'selected' : '' ?>><?= $e($t('users.inactive')) ?></option>
                                </select>
                            </div>
                            <div class="col-md-2"><button class="btn btn-sm btn-primary" type="submit"><?= $e($t('users.save')) ?></button></div>
                        </form>
                        <form method="post" action="/admin/users/<?= (int) $user['id'] ?>/password" class="row g-2 mt-1">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <div class="col-md-4"><input class="form-control" type="password" name="password" minlength="12" placeholder="<?= $e($t('users.reset_password')) ?>" required></div>
                            <div class="col-md-2"><button class="btn btn-sm btn-outline-secondary" type="submit"><?= $e($t('users.reset_password')) ?></button></div>
                        </form>
                        <form method="post" action="/admin/users/<?= (int) $user['id'] ?>/revoke-sessions" class="mt-1">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <button class="btn btn-sm btn-outline-danger" type="submit"><?= $e($t('users.revoke_sessions')) ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php unset($_SESSION['flash'], $_SESSION['flash_error']); ?>
