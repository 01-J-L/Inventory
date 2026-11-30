<?php
/**
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var list<array<string, mixed>> $categories
 */
use App\Core\View;

$t = $pager['totals'];
$valuation = canSeeValuation();
$columns = [
    ['key' => 'sku', 'label' => 'SKU', 'class' => 'whitespace-nowrap'],
    ['key' => 'name', 'label' => 'Product', 'render' => static fn ($p) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('products.show', ['id' => $p['id']])) . '">' . e($p['name']) . '</a>'
        . ($p['category_name'] ? '<div class="mt-0.5 text-xs text-slate-500">' . e($p['category_name']) . '</div>' : '')],
    ['key' => 'stock_qty', 'label' => 'In stock', 'align' => 'end', 'render' => static fn ($p) => '<span class="font-semibold">' . e(number_format((int) $p['stock_qty'])) . '</span> <span class="text-xs text-slate-500">' . e($p['unit'] ?? '') . '</span>'],
    ['key' => 'reorder_level', 'label' => 'Minimum', 'align' => 'end', 'render' => static fn ($p) => e(number_format((int) $p['reorder_level']))],
    ['key' => 'state', 'label' => 'Stock', 'render' => static fn ($p) => stock_badge($p['stock_qty'], $p['reorder_level']) . ($p['status'] === 'draft' ? ' ' . product_status_badge('draft') : '')],
];
if ($valuation) {
    $columns[] = ['key' => 'avg_cost', 'label' => 'Avg cost', 'align' => 'end', 'render' => static fn ($p) => (float) $p['avg_cost'] > 0 ? e(peso($p['avg_cost'])) : '—'];
    $columns[] = ['key' => 'cost_value', 'label' => 'Stock value', 'align' => 'end', 'render' => static fn ($p) => e(peso($p['cost_value']))];
}
$columns[] = ['key' => 'last_movement_at', 'label' => 'Last movement', 'class' => 'whitespace-nowrap', 'render' => static fn ($p) => $p['last_movement_at'] ? e(local_datetime($p['last_movement_at'], 'M j, Y')) : '—'];
?>
<div class="no-print mb-4 flex flex-wrap justify-end gap-2">
    <a class="btn btn-secondary" href="<?= e(route('inventory.movements')) ?>"><?= icon('list') ?>Stock movements</a>
    <?php if (hasPermission('inventory.adjust')): ?>
        <a class="btn btn-secondary" href="<?= e(route('inventory.adjust')) ?>"><?= icon('sliders') ?>Adjust stock</a>
    <?php endif; ?>
    <a class="btn btn-primary" href="<?= e(query_url('inventory.index', $query + ['print' => '1'])) ?>"><?= icon('printer') ?>Printable report</a>
</div>

<div class="print-only mb-4">
    <h1 class="text-xl font-bold"><?= e(config('app.name')) ?> — Inventory report</h1>
    <div class="text-sm text-slate-500">Printed <?= e(now_local()->format('M j, Y g:i A')) ?> by <?= e(currentUser()['full_name'] ?? '') ?></div>
</div>

<div class="grid grid-cols-2 gap-4 xl:grid-cols-4">
    <div><?= View::component('stat_card', ['label' => 'Products listed', 'value' => number_format((int) $t['products']), 'icon' => 'box', 'tone' => 'primary']) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Units in stock', 'value' => number_format((int) $t['units']), 'icon' => 'layers', 'tone' => 'success']) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Low stock', 'value' => number_format((int) $t['low_count']), 'icon' => 'alert', 'tone' => 'warning',
        'href' => query_url('inventory.index', ['stock' => 'low'])]) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Out of stock', 'value' => number_format((int) $t['out_count']), 'icon' => 'alert', 'tone' => 'danger',
        'href' => query_url('inventory.index', ['stock' => 'out'])]) ?></div>
</div>
<?php if ($valuation): ?>
<div class="mt-4 grid gap-4 sm:grid-cols-2">
    <div><?= View::component('stat_card', ['label' => 'Stock value at cost', 'value' => peso($t['cost_value']), 'icon' => 'coins', 'tone' => 'neutral', 'hint' => 'Moving average cost']) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Stock value at selling price', 'value' => peso($t['retail_value']), 'icon' => 'trend', 'tone' => 'neutral', 'hint' => 'Before discounts']) ?></div>
</div>
<?php endif; ?>

<div class="mt-6 no-print">
    <?= View::component('filters', ['route' => 'inventory.index', 'query' => $query, 'fields' => [
        ['name' => 'q', 'label' => 'Search name, SKU or barcode', 'type' => 'search'],
        ['name' => 'category', 'label' => 'Category', 'type' => 'select', 'options' => ['' => 'All'] + array_column($categories, 'name', 'id')],
        ['name' => 'stock', 'label' => 'Stock', 'type' => 'select', 'options' => ['' => 'Any', 'ok' => 'In stock', 'low' => 'Low', 'out' => 'Out of stock']],
        ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'Draft + active', 'active' => 'Active', 'draft' => 'Draft']],
    ]]) ?>
</div>
<div class="card overflow-hidden">
    <?= View::component('data_table', [
        'caption' => 'Inventory summary',
        'empty' => $query === [] ? 'No products registered yet.' : 'No products match these filters.',
        'columns' => $columns,
        'rows' => $pager['data'],
    ]) ?>
    <div class="no-print border-t border-slate-100 px-5 py-3"><?= View::component('pagination', ['pager' => $pager, 'route' => 'inventory.index', 'query' => $query]) ?></div>
</div>
<?php if (!empty($printMode)): ?>
<div class="no-print mt-4 flex flex-wrap items-center gap-3">
    <button type="button" class="btn btn-primary" data-print><?= icon('printer') ?>Print this report</button>
    <span class="text-xs text-slate-500">Shows up to 100 products per page.</span>
</div>
<?php endif; ?>
