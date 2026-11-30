<?php
/**
 * One distributor: details, profit for a period (frozen costs), profit by
 * product, account statement (transaction history with running balance) and
 * payments received.
 *
 * @var array<string, mixed> $distributor
 * @var array<string, string> $query
 * @var array<string, mixed> $summary
 * @var list<array<string, mixed>> $products
 * @var array<string, mixed> $ledger
 * @var list<array<string, mixed>> $accounts
 * @var array<string, string> $methods
 * @var bool $showProfit
 * @var bool $printMode
 */
use App\Core\View;

$d = $distributor;
$id = (int) $d['id'];
$s = $summary;
$active = $d['status'] === 'active';
$period = isset($query['from']) || isset($query['to'])
    ? (isset($query['from']) ? local_date($query['from']) : 'start') . ' – ' . (isset($query['to']) ? local_date($query['to']) : 'today')
    : 'All time';
?>
<div class="no-print mb-3 flex flex-wrap items-center gap-2">
    <?= $active ? '<span class="badge badge-soft-success">Active</span>' : '<span class="badge badge-soft-neutral">Inactive</span>' ?>
    <span class="badge badge-soft-neutral"><?= $d['distributor_type'] === 'direct' ? 'Direct channel' : 'Distributor' ?></span>
    <span class="badge <?= e((int) $d['credit_allowed'] ? 'badge-soft-warning' : 'badge-soft-neutral') ?>"><?= (int) $d['credit_allowed'] ? 'Credit allowed' : 'Pays in full' ?></span>
    <div class="ml-auto flex flex-wrap gap-2">
        <a class="btn btn-secondary" href="<?= e(route('sales.index', ['distributor' => $id])) ?>"><?= icon('receipt') ?>Sales</a>
        <a class="btn btn-secondary" href="<?= e(query_url('distributors.show', $query + ['id' => $id], ['print' => '1'])) ?>"><?= icon('printer') ?>Statement</a>
        <?php if (hasPermission('distributors.manage')): ?>
            <a class="btn btn-primary" href="<?= e(route('distributors.edit', ['id' => $id])) ?>"><?= icon('edit') ?>Edit</a>
            <form method="post" class="m-0" action="<?= e(route('distributors.status', ['id' => $id])) ?>"
                 <?= $active ? 'data-confirm="Deactivate ' . e($d['name']) . '? They can no longer be chosen at the POS. History and balance are kept." data-confirm-button="Deactivate"' : '' ?>>
                <?= csrf_field() ?><input type="hidden" name="status" value="<?= $active ? 'inactive' : 'active' ?>">
                <button class="btn <?= $active ? 'btn-danger' : 'btn-primary' ?>" type="submit"><?= $active ? 'Deactivate' : 'Activate' ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="print-only mb-3">
    <h1 class="text-lg font-bold">Statement of account: <?= e($d['name']) ?></h1>
    <div class="text-xs">Naturganic Corpo · <?= e($period) ?> · printed <?= e(now_local()->format('M j, Y g:i A')) ?></div>
</div>

<div class="card mb-3 no-print">
    <div class="card-body pb-0">
        <?= View::component('filters', ['route' => 'distributors.show', 'routeParams' => ['id' => $id], 'query' => $query, 'fields' => [
            ['name' => 'from', 'label' => 'From', 'type' => 'date'],
            ['name' => 'to', 'label' => 'To', 'type' => 'date'],
        ]]) ?>
    </div>
</div>

<div class="mb-3 grid grid-cols-2 gap-3 xl:grid-cols-4">
    <?= View::component('stat_card', ['label' => 'Sales · ' . $period, 'value' => peso($s['sales']), 'icon' => 'receipt', 'tone' => 'primary',
        'hint' => number_format((int) $s['orders']) . ' sales · ' . number_format((int) $s['units']) . ' units']) ?>
    <?php if ($showProfit): ?>
    <?= View::component('stat_card', ['label' => 'Gross profit', 'value' => peso($s['profit']), 'icon' => 'chart', 'tone' => 'success', 'hint' => 'Cost ' . peso($s['cost'])]) ?>
    <?= View::component('stat_card', ['label' => 'Margin', 'value' => pct($s['margin']), 'icon' => 'chart', 'tone' => 'neutral', 'hint' => 'Gross profit ÷ sales']) ?>
    <?php endif; ?>
    <?= View::component('stat_card', ['label' => 'Balance (all time)', 'value' => abs((float) $s['balance']) < 0.005 ? 'Settled' : ((float) $s['balance'] < 0 ? peso(abs((float) $s['balance'])) . ' credit' : peso($s['balance'])),
        'icon' => 'wallet', 'tone' => (float) $s['balance'] > 0 ? 'warning' : 'success', 'hint' => $s['open_orders'] . ' unpaid sale' . ($s['open_orders'] === 1 ? '' : 's')]) ?>
</div>

<div class="grid gap-4 xl:grid-cols-12">
    <div class="xl:col-span-8">
        <?php if ($showProfit): ?>
        <div class="card mb-3">
            <div class="card-header">
                <h2 class="section-title">Profit by product · <?= e($period) ?></h2>
                <span class="text-xs text-slate-500">Cost and price as recorded at each sale</span>
            </div>
            <?= View::component('data_table', [
                'caption' => 'Profit by product',
                'empty' => 'No sales to this distributor in this period.',
                'columns' => [
                    ['key' => 'name', 'label' => 'Product', 'render' => static fn ($r) => '<a href="' . e(route('products.show', ['id' => $r['id']])) . '">' . e($r['name']) . '</a><div class="mt-0.5 text-xs text-slate-500">' . e($r['sku']) . '</div>'],
                    ['key' => 'qty', 'label' => 'Qty', 'align' => 'end', 'render' => static fn ($r) => e(number_format((int) $r['qty']))],
                    ['key' => 'avg_unit_cost', 'label' => 'Product cost', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['avg_unit_cost'])) . '<div class="mt-0.5 text-xs text-slate-500">per unit</div>'],
                    ['key' => 'avg_unit_price', 'label' => 'Selling price', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['avg_unit_price'])) . '<div class="mt-0.5 text-xs text-slate-500">per unit, after discounts</div>'],
                    ['key' => 'sales', 'label' => 'Sales', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['sales']))],
                    ['key' => 'cost', 'label' => 'Cost', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['cost']))],
                    ['key' => 'profit', 'label' => 'Gross profit', 'align' => 'end', 'render' => static fn ($r) => '<span class="font-semibold' . ((float) $r['profit'] < 0 ? ' text-red-600' : '') . '">' . e(peso($r['profit'])) . '</span>'],
                    ['key' => 'margin', 'label' => 'Margin', 'align' => 'end', 'render' => static fn ($r) => e(pct($r['margin']))],
                ],
                'rows' => $products,
            ]) ?>
            <?php if ($products !== []): ?>
            <div class="card-body pt-2 text-sm">
                <div class="flex flex-wrap justify-end gap-4">
                    <?php if ((float) $s['order_discounts'] > 0): ?><span>Order discounts: <strong>− <?= e(peso($s['order_discounts'])) ?></strong></span><?php endif; ?>
                    <span>Total gross profit: <strong><?= e(peso($s['profit'])) ?></strong> on <?= e(peso($s['sales'])) ?> (<?= e(pct($s['margin'])) ?>)</span>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header">
                <h2 class="section-title">Transaction history · <?= e($period) ?></h2>
                <span class="text-xs text-slate-500">Sales add to the balance, payments reduce it</span>
            </div>
            <div class="table-wrap">
                <table class="table app-table">
                    <caption class="sr-only">Transaction history</caption>
                    <thead><tr><th>Date</th><th>Transaction</th><th class="text-right">Sale</th><th class="text-right">Payment</th><th class="text-right">Balance</th></tr></thead>
                    <tbody>
                    <?php if (isset($query['from'])): ?>
                        <tr class="bg-slate-50"><td data-label="Date"><div class="cell"><?= e(local_date($query['from'])) ?></div></td><td data-label="Transaction"><div class="cell">Balance brought forward</div></td>
                            <td></td><td></td><td data-label="Balance" class="text-right font-semibold"><div class="cell"><?= e(peso($ledger['opening'])) ?></div></td></tr>
                    <?php endif; ?>
                    <?php if ($ledger['rows'] === []): ?>
                        <tr><td colspan="5" class="py-4 text-center text-slate-500">No transactions in this period.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($ledger['rows'] as $r): $muted = !$r['counts']; ?>
                        <tr class="<?= $muted ? 'text-slate-500' : '' ?>">
                            <td data-label="Date" class="whitespace-nowrap"><div class="cell"><?= e(local_datetime($r['at'], 'M j, Y g:i A')) ?></div></td>
                            <td data-label="Transaction"><div class="cell">
                                <?php if ($r['kind'] === 'sale'): ?>
                                    Sale <a href="<?= e(route('sales.show', ['id' => $r['ref_id']])) ?>"><?= e($r['reference']) ?></a>
                                    <?php if ($r['state'] === 'voided'): ?><span class="badge badge-soft-danger">Voided</span><?php else: ?><?= payment_status_badge($r['payment_status']) ?><?php endif; ?>
                                <?php else: ?>
                                    Payment · <?= e(method_label((string) $r['method'])) ?> into <?= e($r['account']) ?><?= $r['reference'] ? ' · Ref. ' . e($r['reference']) : '' ?>
                                    <?php if ($r['sale_id']): ?><span class="text-xs">for <a href="<?= e(route('sales.show', ['id' => $r['sale_id']])) ?>"><?= e($r['sale_number']) ?></a></span>
                                    <?php else: ?><span class="badge badge-soft-neutral">On account</span><?php endif; ?>
                                    <?php if ($r['state'] === 'reversed'): ?><span class="badge badge-soft-danger">Reversed</span><?php endif; ?>
                                <?php endif; ?>
                                <div class="mt-0.5 text-xs text-slate-500">by <?= e($r['by_name']) ?></div>
                            </div></td>
                            <td data-label="Sale" class="text-right whitespace-nowrap"><div class="cell<?= $muted ? ' line-through' : '' ?>"><?= $r['debit'] !== null ? e(peso($r['debit'])) : '' ?></div></td>
                            <td data-label="Payment" class="text-right whitespace-nowrap"><div class="cell<?= $muted ? ' line-through' : '' ?>"><?= $r['credit'] !== null ? e(peso($r['credit'])) : '' ?></div></td>
                            <td data-label="Balance" class="text-right whitespace-nowrap font-semibold"><div class="cell"><?= e(peso($r['balance'])) ?></div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th colspan="4" class="text-right">Balance at end of period</th><th class="text-right"><?= e(peso($ledger['closing'])) ?></th></tr></tfoot>
                </table>
            </div>
        </div>
    </div>

    <div class="no-print xl:col-span-4">
        <div class="card mb-3">
            <div class="card-header"><h2 class="section-title">Details</h2></div>
            <div class="card-body">
                <dl class="details-list">
                    <dt>Contact</dt><dd><?= e($d['contact_person'] ?? '—') ?></dd>
                    <dt>Phone</dt><dd><?= e($d['phone'] ?? '—') ?></dd>
                    <dt>Email</dt><dd><?= $d['email'] ? '<a href="mailto:' . e($d['email']) . '">' . e($d['email']) . '</a>' : '—' ?></dd>
                    <dt>Address</dt><dd><?= nl2br(e($d['address'] ?? '—')) ?></dd>
                    <dt>Notes</dt><dd><?= nl2br(e($d['notes'] ?? '—')) ?></dd>
                    <dt>Registered</dt><dd><?= e(local_datetime($d['created_at'], 'M j, Y')) ?><?= $d['created_by_name'] ? ' by ' . e($d['created_by_name']) : ' (workbook import)' ?></dd>
                </dl>
            </div>
        </div>

        <?php if (hasPermission('sales.create') && $active && $accounts !== []): ?>
        <div class="card mb-3">
            <div class="card-header"><h2 class="section-title">Receive a payment</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e(route('distributors.payments.store', ['id' => $id])) ?>" novalidate
                       data-confirm="Record this payment from <?= e($d['name']) ?>?" data-confirm-button="Record payment" data-confirm-variant="primary">
                    <?= csrf_field() ?>
                    <?= View::component('form_field', ['name' => 'amount', 'label' => 'Amount received (' . currency_symbol() . ')', 'type' => 'number', 'required' => true,
                        'value' => (float) $s['balance'] > 0 ? (string) $s['balance'] : '', 'attrs' => ['min' => '0.01', 'step' => '0.01', 'inputmode' => 'decimal']]) ?>
                    <div class="grid gap-x-4 sm:grid-cols-2">
                        <div><?= View::component('form_select', ['name' => 'payment_method', 'label' => 'Method', 'required' => true, 'options' => $methods, 'value' => 'cash']) ?></div>
                        <div><?= View::component('form_select', ['name' => 'financial_account_id', 'label' => 'Into', 'required' => true, 'options' => array_column($accounts, 'name', 'id'), 'value' => (string) $accounts[0]['id']]) ?></div>
                    </div>
                    <?= View::component('form_field', ['name' => 'reference_no', 'label' => 'Reference no.', 'help' => 'Required for GCash, bank transfer and cheque.', 'attrs' => ['maxlength' => 60]]) ?>
                    <?= View::component('form_field', ['name' => 'remarks', 'label' => 'Remarks', 'attrs' => ['maxlength' => 255]]) ?>
                    <div class="mb-4">
                        <input type="hidden" name="apply" value="0">
                        <div class="flex items-start gap-2">
                            <input class="form-check mt-1" type="checkbox" id="field-apply" name="apply" value="1" checked>
                            <label class="text-sm font-medium text-slate-700" for="field-apply">Apply to the oldest unpaid sales first</label>
                        </div>
                        <div class="form-help">Anything left over stays on account as credit. Untick to keep the whole amount on account.</div>
                    </div>
                    <button type="submit" class="btn btn-primary">Record payment</button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php
        $onAccount = array_values(array_filter($ledger['rows'], static fn ($r) => $r['kind'] === 'payment' && $r['sale_id'] === null));
        if ($onAccount !== [] && hasPermission('sales.void')): ?>
        <div class="card">
            <div class="card-header"><h2 class="section-title">Payments on account</h2></div>
            <ul class="divide-y divide-slate-100">
                <?php foreach ($onAccount as $p): ?>
                <li class="px-5 py-3">
                    <div class="flex justify-between gap-2"><span class="font-semibold<?= $p['state'] === 'reversed' ? ' line-through text-slate-500' : '' ?>"><?= e(peso($p['credit'])) ?></span>
                        <span class="text-xs text-slate-500"><?= e(local_datetime($p['at'], 'M j, Y')) ?></span></div>
                    <?php if ($p['state'] === 'posted'): ?>
                    <form method="post" class="mt-1 flex gap-2" action="<?= e(route('distributors.payments.reverse', ['id' => $id, 'payment' => $p['ref_id']])) ?>"
                          data-confirm="Reverse this <?= e(peso($p['credit'])) ?> payment on account?" data-confirm-button="Reverse">
                        <?= csrf_field() ?>
                        <label class="sr-only" for="rev-<?= (int) $p['ref_id'] ?>">Reason</label>
                        <input class="form-input text-sm" id="rev-<?= (int) $p['ref_id'] ?>" name="reversal_reason" placeholder="Reason" required minlength="5" maxlength="500">
                        <button class="btn btn-sm btn-danger" type="submit">Reverse</button>
                    </form>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <div class="card-body text-xs text-slate-500">Payments applied to a sale are reversed from that sale's page.</div>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php if ($printMode): ?>
<div class="no-print mt-3"><button type="button" class="btn btn-primary" data-print><?= icon('printer') ?>Print statement</button></div>
<?php endif; ?>
