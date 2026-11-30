<?php
/**
 * @var list<array<string, mixed>> $accounts
 * @var array<string, mixed> $monitor
 * @var list<array<string, mixed>> $recent
 */
use App\Core\View;
use App\Support\Money;

$active = array_values(array_filter($accounts, static fn ($a) => (int) $a['is_active'] === 1));
$total = array_sum(array_map(static fn ($a) => Money::toCents((string) $a['balance']), $accounts));
$manage = hasPermission('finance.manage');
$noOpening = array_values(array_filter($active, static fn ($a) => (int) $a['has_opening'] === 0));
?>
<?php if ($manage): ?>
<div class="mb-3 flex flex-wrap justify-end gap-2">
    <a class="btn btn-secondary" href="<?= e(route('funds.deposit')) ?>"><?= icon('truck') ?>Supplier deposit</a>
    <a class="btn btn-secondary" href="<?= e(route('funds.transfer')) ?>">⇄ Transfer</a>
    <a class="btn btn-secondary" href="<?= e(route('expenses.create')) ?>"><?= icon('wallet') ?>Expense</a>
    <a class="btn btn-primary" href="<?= e(route('funds.entry')) ?>"><?= icon('plus') ?>Income / adjustment</a>
</div>
<?php endif; ?>

<?php if ($noOpening !== [] && $manage): ?>
<div class="alert alert-warning mb-3">
    <span>No opening balance recorded for <?= e(implode(', ', array_column($noOpening, 'name'))) ?>, so balances count only what was recorded in this system.</span>
    <a class="font-semibold underline" href="<?= e(route('funds.accounts')) ?>">Record opening balances</a>
    <span>(the workbook's COMPANY FUNDS opening needs its date, Q7).</span>
</div>
<?php endif; ?>

<div class="mb-3 grid grid-cols-2 gap-3 xl:grid-cols-4">
    <?= View::component('stat_card', ['label' => 'Total funds', 'value' => peso(Money::fromCents($total)), 'icon' => 'bank',
        'tone' => $total < 0 ? 'danger' : 'primary', 'hint' => count($active) . ' active account' . (count($active) === 1 ? '' : 's')]) ?>
    <?= View::component('stat_card', ['label' => 'Money in this month', 'value' => peso($monitor['month_in']), 'icon' => 'chart', 'tone' => 'success']) ?>
    <?= View::component('stat_card', ['label' => 'Money out this month', 'value' => peso($monitor['month_out']), 'icon' => 'chart', 'tone' => 'warning']) ?>
    <?= View::component('stat_card', ['label' => 'Net this month', 'value' => peso(Money::fromCents(Money::toCents($monitor['month_in']) - Money::toCents($monitor['month_out']))),
        'icon' => 'wallet', 'tone' => 'neutral', 'hint' => 'Includes transfers between accounts']) ?>
</div>

<div class="mb-3 grid gap-3 sm:grid-cols-2 2xl:grid-cols-4">
    <?php foreach ($accounts as $a): $bal = (float) $a['balance']; ?>
    <div class="card relative h-full<?= (int) $a['is_active'] ? '' : ' opacity-75' ?>">
        <div class="card-body">
            <div class="flex items-start justify-between gap-2">
                <div class="font-semibold"><?= e($a['name']) ?></div>
                <span class="badge badge-soft-neutral"><?= e(account_type_label($a['account_type'])) ?><?= $a['account_last4'] ? ' ···' . e($a['account_last4']) : '' ?></span>
            </div>
            <div class="my-1 text-2xl font-bold<?= $bal < 0 ? ' text-red-600' : '' ?>"><?= e(peso($a['balance'])) ?></div>
            <div class="text-xs text-slate-500">This month: <span class="font-semibold text-emerald-600">+<?= e(peso($a['month_in'])) ?></span> · <span class="font-semibold text-red-600">−<?= e(peso($a['month_out'])) ?></span></div>
            <?php if ($bal < 0): ?><div class="mt-1 text-xs text-red-600">Below zero: check for missing income or an opening balance.</div><?php endif; ?>
            <?php if (!(int) $a['is_active']): ?><div class="mt-1 text-xs text-slate-500">Inactive</div><?php endif; ?>
            <a class="absolute inset-0" href="<?= e(route('funds.transactions', ['account' => $a['id']])) ?>"><span class="sr-only">History of <?= e($a['name']) ?></span></a>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<div class="grid gap-3">
    <div class="grid gap-3 xl:grid-cols-12">
        <div class="card h-full xl:col-span-7">
            <div class="card-header"><h2 class="section-title">Total funds, last 30 days</h2></div>
            <div class="card-body">
                <div class="chart-wrap"><canvas data-chart="funds-chart-data" role="img" aria-label="Line chart of total funds at the end of each of the last 30 days"></canvas></div>
                <script type="application/json" id="funds-chart-data"><?= json_encode([
                    'type' => 'line', 'label' => 'Total funds', 'money' => true,
                    'labels' => array_map(static fn ($d) => local_date($d['date'], 'M j'), $monitor['daily']),
                    'values' => array_map(static fn ($d) => (float) $d['balance'], $monitor['daily']),
                ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
            </div>
        </div>
        <div class="card h-full xl:col-span-5">
            <div class="card-header"><h2 class="section-title">This month by type</h2></div>
            <?= View::component('data_table', [
                'caption' => 'Money in and out this month by type',
                'empty' => 'No money moved this month yet.',
                'columns' => [
                    ['key' => 'txn_type', 'label' => 'Type', 'render' => static fn ($r) => e(txn_type_label($r['txn_type'])) . ' <span class="text-xs text-slate-500">(' . (int) $r['n'] . ')</span>'],
                    ['key' => 'amount', 'label' => 'Amount', 'align' => 'end', 'render' => static fn ($r) => signed_amount($r['direction'], $r['amount'])],
                ],
                'rows' => $monitor['month_by_type'],
            ]) ?>
        </div>
    </div>
    <div class="card">
        <div class="card-header">
            <h2 class="section-title">Recent transactions</h2>
            <a class="text-xs font-semibold text-brand-700 hover:underline" href="<?= e(route('funds.transactions')) ?>">Full history</a>
        </div>
        <?= View::component('data_table', [
            'caption' => 'Recent transactions',
            'empty' => 'No transactions yet.',
            'columns' => [
                ['key' => 'txn_date', 'label' => 'Date', 'class' => 'whitespace-nowrap', 'render' => static fn ($t) => e(local_date($t['txn_date']))],
                ['key' => 'description', 'label' => 'Description', 'render' => static fn ($t) => e($t['description']) . '<div class="mt-0.5 text-xs text-slate-500">' . e(txn_type_label($t['txn_type'])) . ' · ' . e($t['account_name']) . '</div>'],
                ['key' => 'amount', 'label' => 'Amount', 'align' => 'end', 'render' => static fn ($t) => signed_amount($t['direction'], $t['amount'])],
            ],
            'rows' => $recent,
        ]) ?>
    </div>
</div>
