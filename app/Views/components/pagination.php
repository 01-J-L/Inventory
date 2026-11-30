<?php
/**
 * Pagination for results of Model::paginate() or the same shape.
 *
 * @var array{page: int, last_page: int, total: int, per_page: int} $pager
 * @var string $route       route name of the current page
 * @var array<string, mixed> $query  current filters (kept on every link)
 */
$page = (int) $pager['page'];
$last = (int) $pager['last_page'];
$from = $pager['total'] === 0 ? 0 : ($page - 1) * $pager['per_page'] + 1;
$to = min($pager['total'], $page * $pager['per_page']);
$window = array_unique(array_filter([1, $page - 1, $page, $page + 1, $last], static fn ($p) => $p >= 1 && $p <= $last));
sort($window);
?>
<div class="mt-4 flex flex-wrap items-center justify-between gap-3">
    <p class="text-sm text-slate-500" aria-live="polite">
        Showing <?= e(number_format($from)) ?>–<?= e(number_format($to)) ?> of <?= e(number_format($pager['total'])) ?>
    </p>
    <?php if ($last > 1): ?>
    <nav aria-label="Pages">
        <ul class="pagination">
            <li>
                <a class="page-link<?= $page <= 1 ? ' disabled' : '' ?>" href="<?= e(query_url($route, $query, ['page' => max(1, $page - 1)])) ?>" aria-label="Previous page">&lsaquo;</a>
            </li>
            <?php $prev = 0; foreach ($window as $p): ?>
                <?php if ($p - $prev > 1): ?><li><span class="page-link disabled">…</span></li><?php endif; ?>
                <li>
                    <a class="page-link<?= $p === $page ? ' active' : '' ?>" href="<?= e(query_url($route, $query, ['page' => $p])) ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= e($p) ?></a>
                </li>
            <?php $prev = $p; endforeach; ?>
            <li>
                <a class="page-link<?= $page >= $last ? ' disabled' : '' ?>" href="<?= e(query_url($route, $query, ['page' => min($last, $page + 1)])) ?>" aria-label="Next page">&rsaquo;</a>
            </li>
        </ul>
    </nav>
    <?php endif; ?>
</div>
