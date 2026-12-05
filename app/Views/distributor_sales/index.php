<?php
/**
 * Distributor downstream sales list (0011).
 *
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var list<array<string, mixed>> $distributors
 * @var list<array<string, mixed>> $products
 */
use App\Core\View;

$t = $pager['totals'];
$badge = ['paid' => 'success', 'partial' => 'warning', 'unpaid' => 'danger'];
?>
<div class="mb-4 flex flex-wrap items-start justify-between gap-3">
    <p class="max-w-3xl text-sm text-slate-500">
        Sales that distributors made to <strong>their own customers</strong>, from stock they bought from <?= e(business_name()) ?>.
        These are not <?= e(business_name()) ?> sales: they never add to <?= e(business_name()) ?> revenue, cash or stock.
    </p>
    <?php if (hasPermission('distributor_sales.manage')): ?>
        <a class="btn btn-primary" href="<?= e(route('distributor_sales.create')) ?>"><?= icon('plus') ?>Record a distributor sale</a>
    <?php endif; ?>
</div>

<div class="mb-4 grid grid-cols-2 gap-4 xl:grid-cols-4">
    <div><?= View::component('stat_card', ['label' => 'Distributor revenue', 'value' => peso($t['revenue']), 'icon' => 'receipt', 'tone' => 'primary', 'hint' => number_format((int) $t['n']) . ' sales listed (voided excluded from amounts)']) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Distributor cost', 'value' => peso($t['cost']), 'icon' => 'box', 'tone' => 'neutral', 'hint' => 'What they paid ' . business_name()]) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Distributor profit', 'value' => peso($t['profit']), 'icon' => 'chart', 'tone' => 'success']) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Customers still owe', 'value' => peso($t['receivable']), 'icon' => 'alert', 'tone' => (float) $t['receivable'] > 0 ? 'warning' : 'neutral', 'hint' => 'Collected ' . peso($t['collected'])]) ?></div>
</div>

<?= View::component('filters', ['route' => 'distributor_sales.index', 'query' => $query, 'fields' => [
    ['name' => 'q', 'label' => 'Search number, customer or seller', 'type' => 'search'],
    ['name' => 'distributor', 'label' => 'Distributor', 'type' => 'select', 'options' => ['' => 'All'] + array_column($distributors, 'name', 'id')],
    ['name' => 'product', 'label' => 'Product', 'type' => 'select', 'options' => ['' => 'All'] + array_column($products, 'name', 'id')],
    ['name' => 'payment', 'label' => 'Payment', 'type' => 'select', 'options' => ['' => 'All', 'unpaid' => 'Unpaid', 'partial' => 'Partial', 'paid' => 'Paid']],
    ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'All', 'completed' => 'Completed', 'voided' => 'Voided']],
    ['name' => 'from', 'label' => 'From', 'type' => 'date'],
    ['name' => 'to', 'label' => 'To', 'type' => 'date'],
]]) ?>

<div class="card">
    <?= View::component('data_table', [
        'caption' => 'Distributor downstream sales',
        'empty' => $query === [] ? 'No distributor sales recorded yet.' : 'No distributor sales match these filters.',
        'columns' => [
            ['key' => 'sale_number', 'label' => 'Sale', 'render' => static fn ($r) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('distributor_sales.show', ['id' => $r['id']])) . '">'
                . e($r['sale_number']) . '</a><div class="muted">' . e(local_datetime($r['sale_date'], 'M j, Y g:i A')) . '</div>'],
            ['key' => 'distributor_name', 'label' => 'Distributor'],
            ['key' => 'customer_name', 'label' => 'Customer', 'render' => static fn ($r) => e($r['customer_name'] ?? 'Walk-in') . '<div class="muted">Sold by ' . e($r['seller_name']) . '</div>'],
            ['key' => 'units', 'label' => 'Units', 'align' => 'end', 'render' => static fn ($r) => e(number_format((int) $r['units']))],
            ['key' => 'total', 'label' => 'Total', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['total']))],
            ['key' => 'gross_profit', 'label' => 'Profit', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['gross_profit']))],
            ['key' => 'balance_due', 'label' => 'Customer owes', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['balance_due']))],
            ['key' => 'payment_status', 'label' => 'Status', 'render' => static fn ($r) => $r['status'] === 'voided'
                ? '<span class="badge badge-neutral">Voided</span>'
                : '<span class="badge badge-' . e($badge[$r['payment_status']] ?? 'neutral') . '">' . e(ucfirst((string) $r['payment_status'])) . '</span>'],
            ['key' => 'encoded_by_name', 'label' => 'Encoded by'],
        ],
        'rows' => $pager['data'],
    ]) ?>
    <?= View::component('pagination', ['pager' => $pager, 'route' => 'distributor_sales.index', 'query' => $query]) ?>
</div>
