<?php
/**
 * Product cost history (0011).
 *
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var list<array<string, mixed>> $productOptions
 * @var list<array<string, mixed>> $userOptions
 */
use App\Core\View;

$labels = ['cost_price' => 'Cost price', 'selling_price' => 'Selling price', 'distributor_price' => 'Distributor price'];
$sources = ['manual' => 'Edited', 'import' => 'Excel import', 'created' => 'Registered', 'migration' => 'Recovered', 'database' => 'Changed in the database'];
?>
<p class="mb-4 max-w-3xl text-sm text-slate-500">
    Every change to a product's cost price, selling price or distributor price: the previous and new value, who made it, when and why.
    A new cost price is the default for future purchases only. Past sales, purchases, receipts and reports keep the values saved on their own lines,
    and the average cost of stock already on hand is not rewritten.
</p>
<?= View::component('filters', ['route' => 'products.cost_history', 'query' => $query, 'fields' => [
    ['name' => 'product', 'label' => 'Product', 'type' => 'select', 'options' => ['' => 'All products'] + array_column($productOptions, 'name', 'id')],
    ['name' => 'type', 'label' => 'Price', 'type' => 'select', 'options' => ['' => 'All prices'] + $labels],
    ['name' => 'from', 'label' => 'From', 'type' => 'date'],
    ['name' => 'to', 'label' => 'To', 'type' => 'date'],
    ['name' => 'user', 'label' => 'Changed by', 'type' => 'select', 'options' => ['' => 'Anyone'] + array_column($userOptions, 'name', 'id')],
]]) ?>
<div class="card">
    <?= View::component('data_table', [
        'caption' => 'Product cost and price changes, newest first',
        'empty' => 'No cost or price changes match these filters.',
        'columns' => [
            ['key' => 'changed_at', 'label' => 'Date and time', 'render' => static fn ($r) => e(local_datetime($r['changed_at'], 'M j, Y g:i A'))],
            ['key' => 'product_name', 'label' => 'Product', 'render' => static fn ($r) => (route_exists('products.show')
                ? '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('products.show', ['id' => $r['product_id']])) . '">' . e($r['product_name']) . '</a>'
                : e($r['product_name'])) . '<div class="muted">' . e($r['sku']) . '</div>'],
            ['key' => 'price_type', 'label' => 'Price', 'render' => static fn ($r) => e($labels[$r['price_type']] ?? $r['price_type'])],
            ['key' => 'old_value', 'label' => 'Previous', 'align' => 'end', 'render' => static fn ($r) => e(money_or_dash($r['old_value']))],
            ['key' => 'new_value', 'label' => 'New', 'align' => 'end', 'render' => static fn ($r) => '<strong>' . e(money_or_dash($r['new_value'])) . '</strong>'],
            ['key' => 'avg_cost_at_change', 'label' => 'Stock cost kept', 'align' => 'end', 'render' => static fn ($r) => $r['price_type'] === 'cost_price' && (int) $r['stock_at_change'] > 0
                ? e(peso($r['avg_cost_at_change'])) . '<div class="muted">' . e(number_format((int) $r['stock_at_change'])) . ' on hand</div>' : '<span class="text-slate-400">—</span>'],
            ['key' => 'reason', 'label' => 'Reason'],
            ['key' => 'changed_by_name', 'label' => 'Changed by', 'render' => static fn ($r) => e($r['changed_by_name'] ?? 'System')
                . '<div class="muted">' . e($sources[$r['source']] ?? $r['source']) . '</div>'],
        ],
        'rows' => $pager['data'],
    ]) ?>
    <?= View::component('pagination', ['pager' => $pager, 'route' => 'products.cost_history', 'query' => $query]) ?>
</div>
