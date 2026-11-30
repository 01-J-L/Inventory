<?php
/**
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var list<array<string, mixed>> $accounts
 */
use App\Core\View;
use App\Services\FinanceService;

$t = $pager['totals'];
$manage = hasPermission('finance.manage');
$columns = [
    ['key' => 'txn_date', 'label' => 'Date', 'class' => 'whitespace-nowrap', 'render' => static fn ($r) => e(local_date($r['txn_date']))
        . '<div class="mt-0.5 text-xs text-slate-500">#' . (int) $r['id'] . '</div>'],
    ['key' => 'description', 'label' => 'Description', 'render' => static fn ($r) => '<span class="' . ($r['reversed_by_txn'] ? 'line-through text-slate-500' : '') . '">' . e($r['description']) . '</span>'
        . ($r['reversed_by_txn'] ? ' <span class="badge badge-soft-danger">Reversed</span>' : '')
        . '<div class="mt-0.5 text-xs text-slate-500">' . e(txn_type_label($r['txn_type'])) . ' · ' . e($r['account_name'])
        . ($r['reference_no'] ? ' · Ref. ' . e($r['reference_no']) : '') . ' · by ' . e($r['created_by_name']) . ' ' . txn_source_link($r) . '</div>'],
    ['key' => 'in', 'label' => 'In', 'align' => 'end', 'render' => static fn ($r) => $r['direction'] === 'in' ? '<span class="font-semibold text-emerald-600">' . e(peso($r['amount'])) . '</span>' : ''],
    ['key' => 'out', 'label' => 'Out', 'align' => 'end', 'render' => static fn ($r) => $r['direction'] === 'out' ? '<span class="font-semibold text-red-600">' . e(peso($r['amount'])) . '</span>' : ''],
];
if ($pager['by_account']) {
    $columns[] = ['key' => 'running_balance', 'label' => 'Balance', 'align' => 'end', 'render' => static fn ($r) => '<span class="font-semibold' . ((float) $r['running_balance'] < 0 ? ' text-red-600' : '') . '">' . e(peso($r['running_balance'])) . '</span>'];
}
if ($manage) {
    $columns[] = ['key' => 'actions', 'label' => '', 'align' => 'end', 'render' => static function ($r) {
        if ($r['reversed_by_txn'] || !in_array($r['txn_type'], FinanceService::REVERSIBLE_HERE, true)) {
            return '';
        }
        return '<form method="post" class="inline-flex gap-1" action="' . e(route('funds.reverse', ['id' => $r['id']])) . '" data-confirm="Reverse this ' . e(peso($r['amount'])) . ' entry'
            . ($r['txn_type'] === 'transfer' ? ' (both sides of the transfer)' : '') . '? A reversal entry dated today is added." data-confirm-button="Reverse">'
            . csrf_field() . '<label class="sr-only" for="rr-' . (int) $r['id'] . '">Reason</label>'
            . '<input class="form-input text-xs" id="rr-' . (int) $r['id'] . '" name="reversal_reason" placeholder="Reason" required minlength="5" maxlength="200">'
            . '<button class="btn btn-sm btn-secondary" type="submit">Reverse</button></form>';
    }];
}
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Funds', 'fallbackRoute' => 'funds.index']) ?></div>
<div class="mb-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
    <?= View::component('stat_card', ['label' => 'Money in', 'value' => peso($t['total_in']), 'icon' => 'chart', 'tone' => 'success', 'hint' => number_format((int) $t['n']) . ' transactions listed']) ?>
    <?= View::component('stat_card', ['label' => 'Money out', 'value' => peso($t['total_out']), 'icon' => 'chart', 'tone' => 'warning']) ?>
    <?= View::component('stat_card', ['label' => 'Net', 'value' => peso($t['net']), 'icon' => 'wallet', 'tone' => 'neutral']) ?>
</div>
<div class="card">
    <div class="card-body pb-0">
        <?= View::component('filters', ['route' => 'funds.transactions', 'query' => $query, 'fields' => [
            ['name' => 'q', 'label' => 'Search description or reference', 'type' => 'search'],
            ['name' => 'account', 'label' => 'Account', 'type' => 'select', 'options' => ['' => 'All accounts'] + array_column($accounts, 'name', 'id')],
            ['name' => 'type', 'label' => 'Type', 'type' => 'select', 'options' => ['' => 'All types'] + FinanceService::TYPE_LABELS],
            ['name' => 'direction', 'label' => 'In / out', 'type' => 'select', 'options' => ['' => 'Both', 'in' => 'Money in', 'out' => 'Money out']],
            ['name' => 'from', 'label' => 'From', 'type' => 'date'],
            ['name' => 'to', 'label' => 'To', 'type' => 'date'],
        ]]) ?>
        <?php if (!$pager['by_account']): ?><p class="-mt-2 text-xs text-slate-500">Choose one account to see its running balance.</p><?php endif; ?>
    </div>
    <?= View::component('data_table', [
        'caption' => 'Financial transactions',
        'empty' => $query === [] ? 'No transactions yet.' : 'No transactions match these filters.',
        'columns' => $columns,
        'rows' => $pager['data'],
    ]) ?>
    <div class="card-body pt-0"><?= View::component('pagination', ['pager' => $pager, 'route' => 'funds.transactions', 'query' => $query]) ?></div>
</div>
<p class="mt-3 text-xs text-slate-500">The money ledger cannot be edited or deleted. Sale, supplier and expense entries are reversed from their own pages; other entries can be reversed here, with a reason.</p>
