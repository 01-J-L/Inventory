<?php
/**
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var list<array<string, mixed>> $distributors
 */
use App\Core\View;

$t = $pager['totals'];
$profit = canSeeMargins();
?>
<?php if (hasPermission('sales.create')): ?>
<div class="d-flex justify-content-end mb-3"><a class="btn btn-primary" href="<?= e(route('pos.index')) ?>"><?= icon('cart', 'icon me-1') ?>New sale</a></div>
<?php endif; ?>
<div class="row g-3 mb-3">
    <div class="col-6 col-xl-3"><?= View::component('stat_card', ['label' => 'Sales listed', 'value' => peso($t['sales']), 'icon' => 'receipt', 'tone' => 'primary', 'hint' => number_format((int) $t['orders']) . ' orders · voided excluded']) ?></div>
    <div class="col-6 col-xl-3"><?= View::component('stat_card', ['label' => 'Collected', 'value' => peso($t['collected']), 'icon' => 'wallet', 'tone' => 'success']) ?></div>
    <div class="col-6 col-xl-3"><?= View::component('stat_card', ['label' => 'Still to collect', 'value' => peso($t['receivable']), 'icon' => 'alert', 'tone' => (float) $t['receivable'] > 0 ? 'warning' : 'neutral',
        'href' => query_url('sales.index', $query, ['payment' => 'partial'])]) ?></div>
    <?php if ($profit): ?>
    <div class="col-6 col-xl-3"><?= View::component('stat_card', ['label' => 'Gross profit', 'value' => peso($t['profit']), 'icon' => 'chart', 'tone' => 'neutral', 'hint' => 'Sales − cost at the time of sale']) ?></div>
    <?php endif; ?>
</div>
<div class="card">
    <div class="card-body pb-0">
        <?= View::component('filters', ['route' => 'sales.index', 'query' => $query, 'fields' => [
            ['name' => 'q', 'label' => 'Search order no. or customer', 'type' => 'search', 'placeholder' => 'e.g. SO-20261128 or LANCE'],
            ['name' => 'customer', 'label' => 'Customer', 'type' => 'select', 'options' => ['' => 'All', 'walk_in' => 'Walk-in', 'distributor' => 'Distributors']],
            ['name' => 'distributor', 'label' => 'Distributor', 'type' => 'select', 'options' => ['' => 'All'] + array_column($distributors, 'name', 'id')],
            ['name' => 'payment', 'label' => 'Payment', 'type' => 'select', 'options' => ['' => 'Any', 'paid' => 'Paid', 'partial' => 'Partly paid', 'unpaid' => 'Unpaid']],
            ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'All', 'completed' => 'Completed', 'voided' => 'Voided']],
            ['name' => 'from', 'label' => 'From', 'type' => 'date'],
            ['name' => 'to', 'label' => 'To', 'type' => 'date'],
        ]]) ?>
    </div>
    <?= View::component('data_table', [
        'caption' => 'Sales',
        'empty' => $query === [] ? 'No sales yet.' : 'No sales match these filters.',
        'columns' => [
            ['key' => 'order_number', 'label' => 'Order', 'class' => 'text-nowrap', 'render' => static fn ($o) => '<a class="fw-semibold" href="' . e(route('sales.show', ['id' => $o['id']])) . '">' . e($o['order_number']) . '</a>'],
            ['key' => 'order_date', 'label' => 'Date', 'class' => 'text-nowrap', 'render' => static fn ($o) => e(local_datetime($o['order_date'], 'M j, Y g:i A'))],
            ['key' => 'customer', 'label' => 'Customer', 'render' => static fn ($o) => e(sale_customer($o)) . '<div class="small text-body-secondary">' . ($o['customer_type'] === 'distributor' ? 'Distributor' : 'Walk-in') . '</div>'],
            ['key' => 'units', 'label' => 'Items', 'align' => 'end', 'render' => static fn ($o) => e(number_format((int) $o['units']))],
            ['key' => 'total', 'label' => 'Total', 'align' => 'end', 'render' => static fn ($o) => '<span class="' . ($o['status'] === 'voided' ? 'text-decoration-line-through text-body-secondary' : 'fw-semibold') . '">' . e(peso($o['total'])) . '</span>'],
            ['key' => 'payment_status', 'label' => 'Payment', 'render' => static fn ($o) => $o['status'] === 'voided' ? '—' : payment_status_badge($o['payment_status'])
                . ($o['payment_status'] !== 'paid' && $o['status'] === 'completed' ? '<div class="small text-danger">' . e(peso((float) $o['total'] - (float) $o['amount_paid'])) . ' due</div>' : '')],
            ['key' => 'status', 'label' => 'Status / cashier', 'render' => static fn ($o) => sale_status_badge($o['status']) . '<div class="small text-body-secondary">' . e($o['cashier']) . '</div>'],
        ],
        'rows' => $pager['data'],
    ]) ?>
    <div class="card-body pt-0"><?= View::component('pagination', ['pager' => $pager, 'route' => 'sales.index', 'query' => $query]) ?></div>
</div>
<p class="small text-body-secondary mt-3 mb-0">Completed sales cannot be edited or deleted. An Owner or Admin can void a sale, which returns the stock and reverses its payments.</p>
