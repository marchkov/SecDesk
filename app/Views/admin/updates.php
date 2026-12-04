<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var callable(?string): string $when */
/** @var array<string, mixed> $state */
/** @var array<string, mixed> $maintenance */
/** @var list<array<string, mixed>> $history */
/** @var array<string, mixed>|null $lastCheck */
$plan = is_array($state['plan'] ?? null) ? $state['plan'] : null;
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('updates.title')) ?></h1>
    <p class="sd-callout"><?= $e($t('updates.intro')) ?></p>
    <?php if (!empty($flash)): ?>
        <div class="alert alert-success"><?= $e((string) $flash) ?></div>
    <?php endif; ?>

    <dl class="row">
        <dt class="col-sm-4"><?= $e($t('updates.installed')) ?></dt>
        <dd class="col-sm-8"><code><?= $e((string) $installedVersion) ?></code></dd>
        <dt class="col-sm-4"><?= $e($t('updates.channel')) ?></dt>
        <dd class="col-sm-8"><code><?= $e((string) $channel) ?></code></dd>
        <dt class="col-sm-4"><?= $e($t('updates.source_online')) ?></dt>
        <dd class="col-sm-8"><?= !empty($onlineEnabled) ? $e($t('common.yes')) : $e($t('common.no')) ?></dd>
        <dt class="col-sm-4"><?= $e($t('updates.public_key')) ?></dt>
        <dd class="col-sm-8"><?= !empty($publicKeyReady) ? $e($t('updates.public_key_ok')) : $e($t('updates.public_key_missing')) ?></dd>
        <dt class="col-sm-4"><?= $e($t('updates.last_check')) ?></dt>
        <dd class="col-sm-8">
            <?php if (is_array($lastCheck)): ?>
                <?= $e((string) ($lastCheck['checked_at'] ?? '')) ?>
                — <?= $e((string) ($lastCheck['available_version'] ?? $t('updates.none'))) ?>
                (<?= $e((string) ($lastCheck['source'] ?? '')) ?>)
            <?php else: ?>
                <?= $e($t('updates.never')) ?>
            <?php endif; ?>
        </dd>
        <dt class="col-sm-4"><?= $e($t('updates.maintenance')) ?></dt>
        <dd class="col-sm-8">
            <?= !empty($maintenance['enabled']) ? $e($t('updates.maintenance_on')) : $e($t('updates.maintenance_off')) ?>
            <?php if (!empty($maintenance['phase'])): ?>
                (<code><?= $e((string) $maintenance['phase']) ?></code>)
            <?php endif; ?>
        </dd>
        <dt class="col-sm-4"><?= $e($t('updates.state')) ?></dt>
        <dd class="col-sm-8"><code><?= $e((string) ($state['phase'] ?? 'idle')) ?></code></dd>
    </dl>

    <div class="d-flex flex-wrap gap-2 mb-4">
        <form method="post" action="/admin/updates/check" class="m-0">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="source" value="online">
            <button class="btn btn-outline-primary" type="submit" <?= empty($onlineEnabled) ? 'disabled' : '' ?>>
                <?= $e($t('updates.check_online')) ?>
            </button>
        </form>
        <form method="post" action="/admin/updates/check" class="m-0">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="source" value="offline">
            <button class="btn btn-outline-secondary" type="submit"><?= $e($t('updates.check_offline')) ?></button>
        </form>
    </div>

    <h2 class="h5"><?= $e($t('updates.import_title')) ?></h2>
    <form method="post" action="/admin/updates/import" enctype="multipart/form-data" class="mb-4">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="mb-2">
            <label class="form-label"><?= $e($t('updates.version')) ?></label>
            <input class="form-control" name="version" required placeholder="0.1.0-alpha.3">
        </div>
        <div class="mb-2">
            <label class="form-label"><?= $e($t('updates.package')) ?></label>
            <input class="form-control" type="file" name="package" required>
        </div>
        <div class="mb-2">
            <label class="form-label"><?= $e($t('updates.manifest')) ?></label>
            <input class="form-control" type="file" name="manifest" required>
        </div>
        <div class="mb-2">
            <label class="form-label"><?= $e($t('updates.signature')) ?></label>
            <input class="form-control" type="file" name="signature" required>
        </div>
        <button class="btn btn-secondary" type="submit"><?= $e($t('updates.import')) ?></button>
    </form>

    <h2 class="h5"><?= $e($t('updates.prepare_title')) ?></h2>
    <p><?= $e($t('updates.prepare_help')) ?></p>
    <form method="post" action="/admin/updates/prepare" class="mb-4">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label"><?= $e($t('updates.version')) ?></label>
                <input class="form-control" name="version" required
                       value="<?= $e((string) ($lastCheck['available_version'] ?? '')) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= $e($t('updates.source')) ?></label>
                <select class="form-select" name="source">
                    <option value="online"><?= $e($t('updates.source_online')) ?></option>
                    <option value="offline"><?= $e($t('updates.source_offline')) ?></option>
                </select>
            </div>
            <div class="col-md-3">
                <button class="btn btn-primary" type="submit"><?= $e($t('updates.prepare')) ?></button>
            </div>
        </div>
    </form>

    <?php if (is_array($plan)): ?>
        <div class="alert alert-warning">
            <p class="mb-1"><?= $e($t('updates.cli_required')) ?></p>
            <pre class="mb-0"><code>php bin/update.php apply --plan=<?= $e((string) ($plan['id'] ?? '')) ?></code></pre>
            <p class="mb-0 mt-2"><small><?= $e($t('updates.cli_user')) ?></small></p>
        </div>
    <?php endif; ?>

    <h2 class="h5"><?= $e($t('updates.history')) ?></h2>
    <div class="table-responsive">
    <table class="table table-striped table-hover align-middle sd-table">
        <thead>
        <tr>
            <th><?= $e($t('updates.when')) ?></th>
            <th><?= $e($t('updates.from')) ?></th>
            <th><?= $e($t('updates.to')) ?></th>
            <th><?= $e($t('updates.source')) ?></th>
            <th><?= $e($t('updates.status')) ?></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($history as $row): ?>
            <tr>
                <td class="sd-time"><?= $e($when(is_string($row['created_at'] ?? null) ? $row['created_at'] : null)) ?></td>
                <td><?= $e((string) ($row['from_version'] ?? '')) ?></td>
                <td><?= $e((string) ($row['to_version'] ?? '')) ?></td>
                <td><?= $e((string) ($row['source'] ?? '')) ?></td>
                <td><?= $e((string) ($row['status'] ?? '')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
