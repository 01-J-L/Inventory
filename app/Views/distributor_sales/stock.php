<?php
/**
 * Distributor inventory (0011): stock each registered distributor holds,
 * kept by its own ledger. It enters only when Naturganic sells to the
 * distributor and leaves when the distributor sells to its customers.
 * Naturganic's own stock is on the Inventory pages and is never mixed in.
 *
 * @var list<array<string, mixed>> $rows
 * @var array<string, mixed> $moves
 * @var array<string, string> $query
 * @var list<array<string, mixed>> $distributors
 * @var list<array<string, mixed>> $products
 */
use App\Core\View;
use App\Support\Money;

$showCost = canSeeMargins();
$canAdjust = hasPermission('distributor_sales.manage') && hasPermission('inventory.adjust');
$units = array_sum(array_map(static fn ($r) => (int) $r['qty'], $rows));
$costValue = array_sum(array_map(static fn ($r) => Money::toCents((string) $r['cost_value']), $rows));
$retailValue = array_sum(array_map(static fn ($r) => Money::toCents((string) $r['retail_value']), $rows));
$typeLabels = [
    'transfer_in' => 'Bought from ' . business_name(), 'transfer_reversal' => business_name() . ' sale voided', 'sale' => 'Sold to a customer',
    'void_return' => 'Customer sale voided', 'adjustment_in' => 'Adjustment (added)', 'adjustment_out' => 'Adjustment (removed)',
];
$distOptions = ['' => 'All distributors'] + array_column($distributors, 'name', 'id');
?>
<p class="mb-4 max-w-3xl text-sm text-slate-500">
    Stock held by each registered distributor. It comes only from what the distributor buys from <?= e(business_name()) ?> at the Point of sale,
    and goes down when the distributor sells to its own customers. <?= e(business_name()) ?>'s own stock is counted separately and is never changed here.
</p>

<div class="mb-4 grid grid-cols-2 gap-4 xl:grid-cols-3">
    <div><?= View::component('stat_card', ['label' => 'Units held by distributors', 'value' => number_format($units), 'icon' => 'layers', 'tone' => 'primary']) ?></div>
    <?php if ($showCost): ?><div><?= View::component('stat_card', ['label' => 'Value at distributor cost', 'value' => peso(Money::fromCents($costValue)), 'icon' => 'box', 'tone' => 'neutral', 'hint' => 'What they paid ' . business_name()]) ?></div><?php endif; ?>
    <div><?= View::component('stat_card', ['label' => 'Value at suggested retail', 'value' => peso(Money::fromCents($retailValue)), 'icon' => 'receipt', 'tone' => 'neutral']) ?></div>
</div>

<?= View::component('filters', ['route' => 'distributor_stock.index', 'query' => $query, 'fields' => [
    ['name' => 'q', 'label' => 'Search product or distributor', 'type' => 'search'],
    ['name' => 'distributor', 'label' => 'Distributor', 'type' => 'select', 'options' => $distOptions],
    ['name' => 'product', 'label' => 'Product', 'type' => 'select', 'options' => ['' => 'All products'] + array_column($products, 'name', 'id')],
    ['name' => 'stock', 'label' => 'Stock', 'type' => 'select', 'options' => ['' => 'Any', 'in' => 'In stock', 'out' => 'Sold out']],
]]) ?>

<div class="card mb-6">
    <div class="card-header"><h2 class="section-title">Stock on hand</h2></div>
    <?php
    $cols = [
        ['key' => 'distributor_name', 'label' => 'Distributor', 'render' => static fn ($r) => e($r['distributor_name']) . ($r['distributor_status'] !== 'active' ? ' <span class="badge badge-neutral">Inactive</span>' : '')],
        ['key' => 'product_name', 'label' => 'Product', 'render' => static fn ($r) => e($r['product_name']) . '<div class="muted">' . e($r['sku']) . '</div>'],
        ['key' => 'received', 'label' => 'Bought', 'align' => 'end', 'render' => static fn ($r) => e(number_format((int) $r['received']))],
        ['key' => 'sold', 'label' => 'Sold', 'align' => 'end', 'render' => static fn ($r) => e(number_format((int) $r['sold']))],
        ['key' => 'qty', 'label' => 'Held now', 'align' => 'end', 'render' => static fn ($r) => '<strong' . ((int) $r['qty'] === 0 ? ' class="text-red-600"' : '') . '>' . e(number_format((int) $r['qty'])) . '</strong> <span class="muted">' . e($r['unit'] ?? '') . '</span>'],
    ];
    if ($showCost) {
        $cols[] = ['key' => 'avg_cost', 'label' => 'Their average cost', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['avg_cost']))];
        $cols[] = ['key' => 'cost_value', 'label' => 'Value at cost', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['cost_value']))];
    }
    $cols[] = ['key' => 'retail_value', 'label' => 'Value at retail', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['retail_value']))];
    if (hasPermission('distributor_sales.manage') && route_exists('distributor_sales.create')) {
        $cols[] = ['key' => 'act', 'label' => 'Actions', 'render' => static fn ($r) => (int) $r['qty'] > 0 && $r['distributor_status'] === 'active'
            ? '<a class="text-sm font-semibold text-brand-700 hover:underline" href="' . e(route('distributor_sales.create')) . '?distributor=' . (int) $r['distributor_id'] . '">Record a sale</a>' : ''];
    }
    ?>
    <?= View::component('data_table', ['caption' => 'Stock held by distributors', 'empty' => 'No distributor holds stock yet. Stock appears here when ' . business_name() . ' sells to a registered distributor.',
        'columns' => $cols, 'rows' => $rows]) ?>
</div>

<?php if ($canAdjust && $rows !== []): ?>
<div class="card mb-6">
    <div class="card-header"><h2 class="section-title">Adjust distributor stock</h2></div>
    <div class="card-body">
        <p class="text-sm text-slate-500">For damage, loss or a count correction at the distributor. Added units are valued at the distributor's current average cost, so the average does not change.
            Stock can only be adjusted for products the distributor has received from <?= e(business_name()) ?>.</p>
        <form method="post" action="<?= e(route('distributor_stock.adjust')) ?>" novalidate class="grid gap-x-4 md:grid-cols-2 xl:grid-cols-5"
              data-confirm="Record this distributor stock adjustment? It is kept in the distributor's stock ledger and cannot be edited." data-confirm-button="Save adjustment" data-confirm-variant="primary">
            <?= csrf_field() ?>
            <div><?= View::component('form_select', ['name' => 'distributor_id', 'label' => 'Distributor', 'required' => true, 'placeholder' => 'Choose…', 'options' => array_column($distributors, 'name', 'id')]) ?></div>
            <div><?= View::component('form_select', ['name' => 'product_id', 'label' => 'Product', 'required' => true, 'placeholder' => 'Choose…',
                'options' => array_column(array_values(array_unique(array_map(static fn ($r) => ['id' => $r['product_id'], 'name' => $r['product_name'] . ' (' . $r['sku'] . ')'], $rows), SORT_REGULAR)), 'name', 'id')]) ?></div>
            <div><?= View::component('form_select', ['name' => 'type', 'label' => 'Change', 'required' => true, 'options' => ['adjustment_out' => 'Remove units', 'adjustment_in' => 'Add units (count correction)']]) ?></div>
            <div><?= View::component('form_field', ['name' => 'qty', 'label' => 'Quantity', 'type' => 'number', 'required' => true, 'attrs' => ['min' => 1, 'step' => 1]]) ?></div>
            <div><?= View::component('form_field', ['name' => 'reason', 'label' => 'Reason', 'required' => true, 'attrs' => ['minlength' => 3, 'maxlength' => 255, 'placeholder' => 'e.g. 2 bottles broke']]) ?></div>
            <div class="md:col-span-2 xl:col-span-5"><button type="submit" class="btn btn-primary">Save adjustment</button></div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-header"><h2 class="section-title">Distributor stock ledger</h2><span class="text-sm text-slate-500">Every movement, newest first. Each links to the sale that caused it.</span></div>
    <?php
    $mcols = [
        ['key' => 'created_at', 'label' => 'Date', 'render' => static fn ($m) => e(local_datetime($m['created_at'], 'M j, Y g:i A'))],
        ['key' => 'distributor_name', 'label' => 'Distributor'],
        ['key' => 'product_name', 'label' => 'Product', 'render' => static fn ($m) => e($m['product_name']) . '<div class="muted">' . e($m['sku']) . '</div>'],
        ['key' => 'movement_type', 'label' => 'Movement', 'render' => static fn ($m) => e($typeLabels[$m['movement_type']] ?? $m['movement_type'])
            . ($m['so_id'] && route_exists('sales.show') && hasPermission('sales.view') ? '<div class="muted"><a class="text-brand-700 hover:underline" href="' . e(route('sales.show', ['id' => $m['so_id']])) . '">' . e($m['so_number']) . '</a></div>' : ($m['so_number'] ? '<div class="muted">' . e($m['so_number']) . '</div>' : ''))
            . ($m['ds_id'] ? '<div class="muted"><a class="text-brand-700 hover:underline" href="' . e(route('distributor_sales.show', ['id' => $m['ds_id']])) . '">' . e($m['ds_number']) . '</a></div>' : '')
            . ($m['reason'] && in_array($m['movement_type'], ['adjustment_in', 'adjustment_out'], true) ? '<div class="muted">' . e($m['reason']) . '</div>' : '')],
        ['key' => 'qty_change', 'label' => 'Change', 'align' => 'end', 'render' => static fn ($m) => '<span class="' . ((int) $m['qty_change'] < 0 ? 'text-red-600' : 'text-green-700') . '">' . ((int) $m['qty_change'] > 0 ? '+' : '') . e(number_format((int) $m['qty_change'])) . '</span>'],
        ['key' => 'balance_after', 'label' => 'Held after', 'align' => 'end', 'render' => static fn ($m) => e(number_format((int) $m['balance_after']))],
    ];
    if ($showCost) {
        $mcols[] = ['key' => 'unit_cost', 'label' => 'Unit cost', 'align' => 'end', 'render' => static fn ($m) => e(money_or_dash($m['unit_cost']))];
    }
    $mcols[] = ['key' => 'created_by_name', 'label' => 'Recorded by'];
    ?>
    <?= View::component('data_table', ['caption' => 'Distributor stock ledger', 'empty' => 'No distributor stock movements yet.', 'columns' => $mcols, 'rows' => $moves['data']]) ?>
    <?= View::component('pagination', ['pager' => $moves, 'route' => 'distributor_stock.index', 'query' => $query]) ?>
</div>
