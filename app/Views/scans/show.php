<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var callable(?string): string $when */
/** @var array<string, mixed> $scan */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e((string) $scan['name']) ?></h1>
    <p><?= $e((string) $scan['source']) ?> · <?= $e($t('scans.started')) ?> <span class="sd-time"><?= $e($when(is_string($scan['started_at'] ?? null) ? $scan['started_at'] : null)) ?></span> · <?= $e($t('scans.imported')) ?> <span class="sd-time"><?= $e($when(is_string($scan['imported_at'] ?? null) ? $scan['imported_at'] : null)) ?></span></p>
    <p><?= $e($t('scans.file')) ?>: <?= $e((string) ($scan['original_filename'] ?? '')) ?> · <?= $e((string) ($scan['file_status'] ?? '')) ?></p>
    <?php if (!empty($scan['policy'])): ?><p><?= $e((string) $scan['policy']) ?></p><?php endif; ?>
    <?php if (!empty($scan['metadata_text'])): ?><pre class="sd-card"><?= $e((string) $scan['metadata_text']) ?></pre><?php endif; ?>
</div>
