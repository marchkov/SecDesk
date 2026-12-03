<?php

declare(strict_types=1);

use SecDesk\Support\PageWindow;

/** @var callable(string, array<string, scalar|null>=): string $t */
/** @var callable(?string): string $e */
/** @var array<string, mixed> $pageData */
/** @var array<string, mixed> $pageQuery */
/** @var string $pageAction */
$pageAction = isset($pageAction) ? (string) $pageAction : '';
$pageParam = isset($pageParam) ? (string) $pageParam : 'page';
$pageQuery = is_array($pageQuery ?? null) ? $pageQuery : [];
$page = (int) ($pageData['page'] ?? 1);
$pages = (int) ($pageData['pages'] ?? 1);
$perPage = (int) ($pageData['per_page'] ?? PageWindow::DEFAULT_SIZE);
$total = (int) ($pageData['total'] ?? 0);
$from = (int) ($pageData['from'] ?? 0);
$to = (int) ($pageData['to'] ?? 0);
$link = static function (int $target) use ($pageAction, $pageQuery, $pageParam, $perPage): string {
    $params = $pageQuery;
    unset($params['page'], $params['batch_page']);
    $params['per_page'] = $perPage;
    $params[$pageParam] = $target;

    return $pageAction . '?' . http_build_query($params);
};
$numbers = [1, $pages, $page - 2, $page - 1, $page, $page + 1, $page + 2];
$numbers = array_values(array_unique(array_filter(
    $numbers,
    static fn (int $number): bool => $number >= 1 && $number <= $pages
)));
sort($numbers);
?>
<nav class="sd-pager d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3" aria-label="<?= $e($t('pager.label')) ?>">
    <form method="get" action="<?= $e($pageAction) ?>" class="d-flex align-items-center gap-2 mb-0">
        <?php foreach ($pageQuery as $key => $value): ?>
            <?php if (in_array((string) $key, ['per_page', 'page', 'batch_page'], true) || !is_scalar($value) || (string) $value === '') { continue; } ?>
            <input type="hidden" name="<?= $e((string) $key) ?>" value="<?= $e((string) $value) ?>">
        <?php endforeach; ?>
        <?php if ($pageParam !== 'page'): ?>
            <input type="hidden" name="page" value="<?= $e((string) ($pageQuery['page'] ?? 1)) ?>">
        <?php endif; ?>
        <input type="hidden" name="<?= $e($pageParam) ?>" value="1">
        <label class="form-label mb-0" for="<?= $e($pageParam) ?>-size"><?= $e($t('pager.size')) ?></label>
        <select class="form-select form-select-sm w-auto" id="<?= $e($pageParam) ?>-size" name="per_page" onchange="this.form.submit()">
            <?php foreach (PageWindow::SIZES as $size): ?>
                <option value="<?= $e((string) $size) ?>"<?= $size === $perPage ? ' selected' : '' ?>><?= $e((string) $size) ?></option>
            <?php endforeach; ?>
        </select>
    </form>
    <div><?= $e($t('pager.range', ['from' => (string) $from, 'to' => (string) $to, 'total' => number_format($total)])) ?></div>
    <?php if ($pages > 1): ?>
        <ul class="pagination mb-0">
            <li class="page-item<?= $page <= 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= $e($link(1)) ?>"><?= $e($t('pager.first')) ?></a></li>
            <li class="page-item<?= $page <= 1 ? ' disabled' : '' ?>"><a class="page-link" href="<?= $e($link(max(1, $page - 1))) ?>"><?= $e($t('pager.prev')) ?></a></li>
            <?php $previous = 0; ?>
            <?php foreach ($numbers as $number): ?>
                <?php if ($previous > 0 && $number > $previous + 1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                <li class="page-item<?= $number === $page ? ' active' : '' ?>"><a class="page-link" href="<?= $e($link($number)) ?>"><?= $e((string) $number) ?></a></li>
                <?php $previous = $number; ?>
            <?php endforeach; ?>
            <li class="page-item<?= $page >= $pages ? ' disabled' : '' ?>"><a class="page-link" href="<?= $e($link(min($pages, $page + 1))) ?>"><?= $e($t('pager.next')) ?></a></li>
            <li class="page-item<?= $page >= $pages ? ' disabled' : '' ?>"><a class="page-link" href="<?= $e($link($pages)) ?>"><?= $e($t('pager.last')) ?></a></li>
        </ul>
    <?php endif; ?>
</nav>
