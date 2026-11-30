<?php
/**
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var list<array<string, mixed>> $suppliers
 */
use App\Core\View;

$money = canSeeValuation();
$t = $pager['totals'];
$fields = [
    ['name' => 'q', 'label' => 'Search PO, invoice or supplier', 'type' => 'search', 'placeholder' => 'e.g. PO-20261128 or SI-1043'],
    ['name' => 'supplier', 'label' => 'Supplier', 'type' => 'select', 'options' => ['' => 'All'] + array_column($suppliers, 'name', 'id')],
    ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'All', 'completed' => 'Completed', 'reversed' => 'Reversed']],
    ['name' => 'from', 'label' => 'From', 'type' => 'date'],
    ['name' => 'to', 'label' => 'To', 'type' => 'date'],
];

$columns = [
    ['key' => 'po_number', 'label' => 'Reference', 'class' => 'whitespace-nowrap', 'render' => static fn ($p) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('purchases.show', ['id' => $p['id']])) . '">' . e($p['po_number']) . '</a>'
        . ($p['supplier_invoice_no'] ? '<div class="mt-0.5 text-xs text-slate-500">Inv. ' . e($p['supplier_invoice_no']) . '</div>' : '')],
    ['key' => 'purchase_date', 'label' => 'Date', 'class' => 'whitespace-nowrap', 'render' => static fn ($p) => e(local_date($p['purchase_date']))],
    ['key' => 'supplier_name', 'label' => 'Supplier', 'render' => static fn ($p) => e($p['supplier_name'])],
    ['key' => 'units', 'label' => 'Items', 'align' => 'end', 'render' => static fn ($p) => e(number_format((int) $p['units'])) . '<div class="mt-0.5 text-xs text-slate-500">' . e((string) $p['line_count']) . ' line' . ((int) $p['line_count'] === 1 ? '' : 's') . '</div>'],
    ['key' => 'total', 'label' => 'Total', 'align' => 'end', 'render' => static fn ($p) => '<span class="' . ($p['status'] === 'reversed' ? 'text-slate-400 line-through' : '') . '">' . e(peso($p['total'])) . '</span>'],
];
$columns[] = ['key' => 'status', 'label' => 'Status / by', 'render' => static fn ($p) => purchase_status_badge($p['status']) . '<div class="mt-0.5 text-xs text-slate-500">' . e($p['created_by_name']) . '</div>'];
?>
<?php if (hasPermission('purchases.manage')): ?>
<div class="mb-4 flex justify-end"><a class="btn btn-primary" href="<?= e(route('purchases.create')) ?>"><?= icon('plus') ?>Record stock-in</a></div>
<?php endif; ?>

<?php if ($money): ?>
<div class="mb-4 grid gap-4 sm:grid-cols-2">
    <div><?= View::component('stat_card', ['label' => 'Purchases listed', 'value' => number_format((int) $t['purchases']), 'icon' => 'truck', 'tone' => 'primary']) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Amount purchased', 'value' => peso($t['amount']), 'icon' => 'coins', 'tone' => 'neutral', 'hint' => 'Excludes reversed']) ?></div>
</div>
<?php endif; ?>

<?= View::component('filters', ['route' => 'purchases.index', 'query' => $query, 'fields' => $fields]) ?>
<div class="card overflow-hidden">
    <?= View::component('data_table', [
        'caption' => 'Purchases',
        'empty' => $query === [] ? 'No stock-in recorded yet.' : 'No purchases match these filters.',
        'columns' => $columns,
        'rows' => $pager['data'],
    ]) ?>
    <div class="border-t border-slate-100 px-5 py-3"><?= View::component('pagination', ['pager' => $pager, 'route' => 'purchases.index', 'query' => $query]) ?></div>
</div>
<p class="mt-3 text-xs text-slate-500">Saved purchases cannot be edited or deleted. A mistake is corrected by reversing the purchase, which takes the stock back out.</p>
