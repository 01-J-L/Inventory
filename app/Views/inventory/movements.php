<?php
/**
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var list<array<string, mixed>> $products
 */
use App\Core\View;
use App\Services\InventoryService;
?>
<?= View::component('filters', ['route' => 'inventory.movements', 'query' => $query, 'fields' => [
    ['name' => 'q', 'label' => 'Search product or reason', 'type' => 'search'],
    ['name' => 'product', 'label' => 'Product', 'type' => 'select', 'options' => ['' => 'All products'] + array_combine(array_column($products, 'id'), array_map(static fn ($p) => $p['sku'] . ' — ' . $p['name'], $products))],
    ['name' => 'type', 'label' => 'Type', 'type' => 'select', 'options' => ['' => 'All types'] + InventoryService::MOVEMENT_LABELS],
    ['name' => 'from', 'label' => 'From', 'type' => 'date'],
    ['name' => 'to', 'label' => 'To', 'type' => 'date'],
]]) ?>
<div class="card overflow-hidden">
    <?= View::component('data_table', [
        'caption' => 'Stock movements',
        'empty' => $query === [] ? 'No stock movements recorded yet.' : 'No movements match these filters.',
        'columns' => [
            ['key' => 'created_at', 'label' => 'When', 'class' => 'whitespace-nowrap', 'render' => static fn ($m) => e(local_datetime($m['created_at'], 'M j, Y g:i A'))],
            ['key' => 'product_name', 'label' => 'Product', 'render' => static fn ($m) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('products.show', ['id' => $m['product_id']])) . '">' . e($m['product_name']) . '</a><div class="mt-0.5 text-xs text-slate-500">' . e($m['sku']) . '</div>'],
            ['key' => 'movement_type', 'label' => 'Type', 'render' => static fn ($m) => '<span class="badge badge-neutral">' . e(InventoryService::MOVEMENT_LABELS[$m['movement_type']] ?? $m['movement_type']) . '</span>'],
            ['key' => 'qty_change', 'label' => 'Change', 'align' => 'end', 'render' => static fn ($m) => qty_change($m['qty_change'])],
            ['key' => 'balance_after', 'label' => 'Balance', 'align' => 'end', 'render' => static fn ($m) => e(number_format((int) $m['balance_after']))],
            ['key' => 'reason', 'label' => 'Reason', 'render' => static fn ($m) => e($m['reason'] ?? '—')],
            ['key' => 'user_name', 'label' => 'By', 'render' => static fn ($m) => e($m['user_name'])],
        ],
        'rows' => $pager['data'],
    ]) ?>
    <div class="border-t border-slate-100 px-5 py-3"><?= View::component('pagination', ['pager' => $pager, 'route' => 'inventory.movements', 'query' => $query]) ?></div>
</div>
<p class="mt-3 text-xs text-slate-500">The movement history cannot be edited or deleted. Mistakes are fixed with a new, opposite adjustment.</p>
