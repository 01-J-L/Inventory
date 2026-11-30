<?php
/**
 * @var array<string, mixed> $data rows, walk_in, totals
 * @var array<string, string> $query
 */
use App\Core\View;

$profit = hasPermission('distributor_profit.view');
$t = $data['totals'];
$period = isset($query['from']) || isset($query['to'])
    ? (isset($query['from']) ? local_date($query['from']) : 'start') . ' – ' . (isset($query['to']) ? local_date($query['to']) : 'today')
    : 'all time';
$columns = [
    ['key' => 'name', 'label' => 'Distributor', 'render' => static fn ($d) => '<a class="font-semibold" href="' . e(route('distributors.show', ['id' => $d['id']])) . '">' . e($d['name']) . '</a>'
        . ($d['distributor_type'] === 'direct' ? ' <span class="badge badge-soft-neutral">Direct</span>' : '')
        . ($d['status'] !== 'active' ? ' <span class="badge badge-soft-neutral">Inactive</span>' : '')
        . '<div class="mt-0.5 text-xs text-slate-500">' . e(trim(($d['contact_person'] ?? '') . ' ' . ($d['phone'] ?? '')) ?: '—') . '</div>'],
    ['key' => 'orders', 'label' => 'Sales', 'align' => 'end', 'render' => static fn ($d) => e(number_format((int) $d['orders'])) . '<div class="mt-0.5 text-xs text-slate-500">' . e(number_format((int) $d['units'])) . ' units</div>'],
    ['key' => 'sales', 'label' => 'Sales amount', 'align' => 'end', 'render' => static fn ($d) => e(peso($d['sales']))],
];
if ($profit) {
    $columns[] = ['key' => 'cost', 'label' => 'Cost', 'align' => 'end', 'render' => static fn ($d) => e(peso($d['cost']))];
    $columns[] = ['key' => 'profit', 'label' => 'Gross profit', 'align' => 'end', 'render' => static fn ($d) => '<span class="font-semibold' . ((float) $d['profit'] < 0 ? ' text-red-600' : '') . '">' . e(peso($d['profit'])) . '</span>'];
    $columns[] = ['key' => 'margin', 'label' => 'Margin', 'align' => 'end', 'render' => static fn ($d) => e(pct($d['margin']))];
}
$columns[] = ['key' => 'balance', 'label' => 'Balance (all time)', 'align' => 'end', 'render' => static fn ($d) => balance_text($d['balance'])
    . ((int) $d['credit_allowed'] === 0 ? '<div class="mt-0.5 text-xs text-slate-500">No credit</div>' : '')];
?>
<?php if (hasPermission('distributors.manage')): ?>
<div class="mb-3 flex justify-end"><a class="btn btn-primary" href="<?= e(route('distributors.create')) ?>"><?= icon('plus') ?>Register distributor</a></div>
<?php endif; ?>

<div class="mb-3 grid grid-cols-2 gap-3 xl:grid-cols-4">
    <?= View::component('stat_card', ['label' => 'Sales, ' . $period, 'value' => peso($t['sales']), 'icon' => 'receipt', 'tone' => 'primary', 'hint' => 'Distributors and walk-in']) ?>
    <?php if ($profit): ?>
    <?= View::component('stat_card', ['label' => 'Gross profit', 'value' => peso($t['profit']), 'icon' => 'chart', 'tone' => 'success', 'hint' => 'Cost as recorded at each sale']) ?>
    <?= View::component('stat_card', ['label' => 'Margin', 'value' => pct($t['margin']), 'icon' => 'chart', 'tone' => 'neutral', 'hint' => 'Gross profit ÷ sales']) ?>
    <?php endif; ?>
    <?= View::component('stat_card', ['label' => 'Owed by distributors', 'value' => peso($t['receivable']), 'icon' => 'wallet', 'tone' => (float) $t['receivable'] > 0 ? 'warning' : 'neutral', 'hint' => 'All time, credits not netted']) ?>
</div>

<div class="card">
    <div class="card-body pb-0">
        <?= View::component('filters', ['route' => 'distributors.index', 'query' => $query, 'fields' => [
            ['name' => 'q', 'label' => 'Search name, contact or phone', 'type' => 'search'],
            ['name' => 'type', 'label' => 'Type', 'type' => 'select', 'options' => ['' => 'All', 'distributor' => 'Distributor', 'direct' => 'Direct']],
            ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'Active', 'inactive' => 'Inactive']],
            ['name' => 'from', 'label' => 'Sales from', 'type' => 'date'],
            ['name' => 'to', 'label' => 'Sales to', 'type' => 'date'],
        ]]) ?>
    </div>
    <?= View::component('data_table', [
        'caption' => 'Distributors',
        'empty' => $query === [] ? 'No distributors registered yet.' : 'No distributors match these filters.',
        'columns' => $columns,
        'rows' => $data['rows'],
    ]) ?>
    <?php $w = $data['walk_in']; ?>
    <div class="card-body border-t">
        <div class="flex flex-wrap gap-4 text-sm">
            <span><strong>Walk-in customers</strong> (<?= e($period) ?>): <?= e(number_format((int) $w['orders'])) ?> sale<?= (int) $w['orders'] === 1 ? '' : 's' ?>, <?= e(peso($w['sales'])) ?></span>
            <?php if ($profit): ?><span>Gross profit <?= e(peso($w['profit'])) ?> · margin <?= e(pct($w['margin'])) ?></span><?php endif; ?>
        </div>
    </div>
</div>
<p class="mt-3 text-xs text-slate-500">Sales figures cover the period chosen (<?= e($period) ?>); voided sales are excluded. Profit uses the cost recorded at the moment of each sale, so later cost changes never alter past profit. Balances are always all-time.</p>
