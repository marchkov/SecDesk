<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var string $driver */
/** @var string $appVersion */
/** @var int $version */
/** @var list<array<string, mixed>> $applied */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('database.title')) ?></h1>
    <p class="sd-callout"><?= $e($t('database.readonly')) ?></p>
    <p>Driver: <strong><?= $e((string) $driver) ?></strong></p>
    <p>Application version: <strong><?= $e((string) $appVersion) ?></strong></p>
    <p>Schema version: <strong><?= (int) $version ?></strong></p>
    <table class="table table-striped table-hover align-middle sd-table">
        <thead><tr><th>Version</th><th>Name</th><th>Applied at (UTC)</th></tr></thead>
        <tbody>
        <?php foreach ($applied as $row): ?>
            <tr>
                <td><?= (int) $row['version'] ?></td>
                <td><?= $e((string) $row['name']) ?></td>
                <td><?= $e((string) $row['applied_at']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
