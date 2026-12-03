<?php

declare(strict_types=1);

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
?>
<div class="sd-card">
    <h1 class="h3"><?= $e($t('import.title')) ?></h1>
    <p><?= $e($t('import.help')) ?></p>
    <?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e((string) $error) ?></div><?php endif; ?>
    <form method="post" action="/import" enctype="multipart/form-data">
        <input type="hidden" name="_csrf" value="<?= $e($csrf ?? '') ?>">
        <div class="mb-3">
            <label class="form-label" for="csvs"><?= $e($t('import.choose')) ?></label>
            <input class="form-control" id="csvs" type="file" name="csvs[]" accept=".csv,text/csv" multiple required>
        </div>
        <button class="btn btn-primary" type="submit"><?= $e($t('import.upload')) ?></button>
    </form>
</div>
