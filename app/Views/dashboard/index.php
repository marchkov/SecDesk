<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('dashboard.title')) ?></h1>
    <div class="sd-callout mt-3">
        <strong><?= $e($t('dashboard.no_scans')) ?></strong>
        <p class="mb-0 mt-2"><?= $e($t('dashboard.empty')) ?></p>
    </div>
</div>
