<?php
/**
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var list<array<string, mixed>> $categories
 * @var list<array<string, mixed>> $accounts
 */
use App\Core\View;
use App\Services\SaleService;

$t = $pager['totals'];
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Funds', 'fallbackRoute' => 'funds.index']) ?></div>
<div class="mb-3 flex flex-wrap justify-end gap-2">
    <a class="btn btn-secondary" href="<?= e(route('expenses.summary')) ?>"><?= icon('chart') ?>Summary</a>
    <a class="btn btn-secondary" href="<?= e(route('expenses.categories')) ?>"><?= icon('tag') ?>Categories</a>
    <?php if (hasPermission('finance.manage')): ?><a class="btn btn-primary" href="<?= e(route('expenses.create')) ?>"><?= icon('plus') ?>Record expense</a><?php endif; ?>
</div>
<div class="mb-3 grid grid-cols-2 gap-3 xl:grid-cols-4">
    <?= View::component('stat_card', ['label' => 'Expenses listed', 'value' => peso($t['total']), 'icon' => 'wallet', 'tone' => 'warning',
        'hint' => number_format((int) $t['posted']) . ' posted · reversed excluded']) ?>
</div>
<div class="card">
    <div class="card-body pb-0">
        <?= View::component('filters', ['route' => 'expenses.index', 'query' => $query, 'fields' => [
            ['name' => 'q', 'label' => 'Search description or reference', 'type' => 'search'],
            ['name' => 'category', 'label' => 'Category', 'type' => 'select', 'options' => ['' => 'All'] + array_column($categories, 'name', 'id')],
            ['name' => 'account', 'label' => 'Paid from', 'type' => 'select', 'options' => ['' => 'All'] + array_column($accounts, 'name', 'id')],
            ['name' => 'method', 'label' => 'Method', 'type' => 'select', 'options' => ['' => 'All'] + SaleService::METHODS],
            ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'All', 'posted' => 'Posted', 'reversed' => 'Reversed']],
            ['name' => 'from', 'label' => 'From', 'type' => 'date'],
            ['name' => 'to', 'label' => 'To', 'type' => 'date'],
        ]]) ?>
    </div>
    <?= View::component('data_table', [
        'caption' => 'Expenses',
        'empty' => $categories === [] ? 'No expense categories yet. Add the categories you use first (Categories button).' : ($query === [] ? 'No expenses recorded yet.' : 'No expenses match these filters.'),
        'columns' => [
            ['key' => 'expense_date', 'label' => 'Date', 'class' => 'whitespace-nowrap', 'render' => static fn ($x) => e(local_date($x['expense_date']))],
            ['key' => 'description', 'label' => 'Expense', 'render' => static fn ($x) => '<a class="font-semibold" href="' . e(route('expenses.show', ['id' => $x['id']])) . '">' . e($x['description']) . '</a>'
                . ($x['attachment_name'] ? ' <span title="Has a supporting document">📎</span>' : '')
                . '<div class="mt-0.5 text-xs text-slate-500">' . e($x['category_name']) . '</div>'],
            ['key' => 'payment_method', 'label' => 'Paid by', 'render' => static fn ($x) => e(method_label($x['payment_method'])) . ' · ' . e($x['account_name'])
                . ($x['reference_no'] ? '<div class="mt-0.5 text-xs text-slate-500">Ref. ' . e($x['reference_no']) . '</div>' : '')],
            ['key' => 'amount', 'label' => 'Amount', 'align' => 'end', 'render' => static fn ($x) => '<span class="font-semibold' . ($x['status'] === 'reversed' ? ' line-through text-slate-500' : '') . '">' . e(peso($x['amount'])) . '</span>'],
            ['key' => 'status', 'label' => 'Status / by', 'render' => static fn ($x) => ($x['status'] === 'reversed' ? '<span class="badge badge-soft-danger">Reversed</span>' : '<span class="badge badge-soft-success">Posted</span>')
                . '<div class="mt-0.5 text-xs text-slate-500">' . e($x['created_by_name']) . '</div>'],
        ],
        'rows' => $pager['data'],
    ]) ?>
    <div class="card-body pt-0"><?= View::component('pagination', ['pager' => $pager, 'route' => 'expenses.index', 'query' => $query]) ?></div>
</div>
