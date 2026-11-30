<?php
/**
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var list<array<string, mixed>> $categories
 * @var list<array<string, mixed>> $suppliers
 */
use App\Core\View;

$canManage = hasPermission('items.manage');
$showMargin = canSeeMargins();
$columns = [
    ['key' => 'sku', 'label' => 'SKU', 'class' => 'whitespace-nowrap'],
    ['key' => 'name', 'label' => 'Product', 'render' => static fn ($p) => '<a href="' . e(route('products.show', ['id' => $p['id']])) . '" class="font-semibold text-brand-700 hover:underline">' . e($p['name']) . '</a>'
        . ($p['category_name'] ? '<div class="mt-0.5 text-xs text-slate-500">' . e($p['category_name']) . '</div>' : '')],
    ['key' => 'unit', 'label' => 'Unit', 'render' => static fn ($p) => e($p['unit'] ?? '—')],
    ['key' => 'cost_price', 'label' => 'Cost', 'align' => 'end', 'render' => static fn ($p) => e(money_or_dash($p['cost_price']))],
    ['key' => 'selling_price', 'label' => 'Selling price', 'align' => 'end', 'render' => static fn ($p) => e(money_or_dash($p['selling_price']))],
];
if ($showMargin) {
    $columns[] = ['key' => 'margin', 'label' => 'Margin', 'align' => 'end', 'render' => static function ($p) {
        $m = \App\Services\ProductService::margin($p['cost_price'], $p['selling_price']);
        return $m === null ? '—' : e(number_format($m['margin_pct'], 1) . '%');
    }];
}
$columns[] = ['key' => 'stock_qty', 'label' => 'In stock', 'align' => 'end', 'render' => static fn ($p) => e(number_format((int) $p['stock_qty']))];
$columns[] = ['key' => 'status', 'label' => 'Status', 'render' => static fn ($p) => product_status_badge($p['status'])
    . ($p['status'] === 'active' ? ' ' . stock_badge($p['stock_qty'], $p['reorder_level']) : '')];
?>
<?php if ($canManage): ?>
<div class="mb-4 flex flex-wrap justify-end gap-2">
    <a class="btn btn-secondary" href="<?= e(route('categories.index')) ?>"><?= icon('tag') ?>Categories</a>
    <a class="btn btn-primary" href="<?= e(route('products.create')) ?>"><?= icon('plus') ?>Register product</a>
</div>
<?php endif; ?>
<?= View::component('filters', [
    'route' => 'products.index',
    'query' => $query,
    'fields' => [
        ['name' => 'q', 'label' => 'Search name, SKU or barcode', 'type' => 'search', 'placeholder' => 'e.g. FULVATEMAX or NGC-0003'],
        ['name' => 'category', 'label' => 'Category', 'type' => 'select', 'options' => ['' => 'All'] + array_column($categories, 'name', 'id')],
        ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'Draft + active', 'active' => 'Active', 'draft' => 'Draft', 'inactive' => 'Inactive']],
        ['name' => 'stock', 'label' => 'Stock', 'type' => 'select', 'options' => ['' => 'Any', 'ok' => 'In stock', 'low' => 'Low', 'out' => 'Out of stock']],
    ],
]) ?>
<div class="card overflow-hidden">
    <?= View::component('data_table', [
        'caption' => 'Products',
        'empty' => $query === [] ? 'No products registered yet.' : 'No products match these filters.',
        'columns' => $columns,
        'rows' => $pager['data'],
    ]) ?>
    <div class="border-t border-slate-100 px-5 py-3">
        <?= View::component('pagination', ['pager' => $pager, 'route' => 'products.index', 'query' => $query]) ?>
    </div>
</div>
<p class="mt-3 text-xs text-slate-500">Stock is changed only by stock-in, sales and authorised adjustments, never by editing a product. <strong>Draft</strong> products have no price yet and cannot be sold.</p>
