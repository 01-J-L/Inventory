<?php
/** @var list<array<string, mixed>> $accounts @var string $today */
use App\Core\View;

$manage = hasPermission('finance.manage');
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Funds', 'fallbackRoute' => 'funds.index']) ?></div>
<div class="grid gap-4 xl:grid-cols-12">
    <div class="<?= $manage ? 'xl:col-span-8' : 'xl:col-span-12' ?>">
        <div class="card">
            <?= View::component('data_table', [
                'caption' => 'Financial accounts',
                'empty' => 'No accounts yet.',
                'columns' => array_values(array_filter([
                    ['key' => 'name', 'label' => 'Account', 'render' => static fn ($a) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('funds.transactions', ['account' => $a['id']])) . '">' . e($a['name']) . '</a>'
                        . '<div class="mt-0.5 text-xs text-slate-500">' . e(account_type_label($a['account_type'])) . ($a['account_last4'] ? ' ···' . e($a['account_last4']) : '') . '</div>'],
                    ['key' => 'balance', 'label' => 'Balance', 'align' => 'end', 'render' => static fn ($a) => '<span class="font-semibold' . ((float) $a['balance'] < 0 ? ' text-red-600' : '') . '">' . e(peso($a['balance'])) . '</span>'
                        . ($a['last_txn'] ? '<div class="mt-0.5 text-xs text-slate-500">last: ' . e(local_date($a['last_txn'])) . '</div>' : '')],
                    ['key' => 'opening', 'label' => 'Opening balance', 'render' => static function ($a) use ($manage, $today) {
                        if ((int) $a['has_opening'] > 0) {
                            return '<span class="badge badge-soft-success">Recorded</span>';
                        }
                        if (!$manage || !(int) $a['is_active']) {
                            return '<span class="badge badge-soft-warning">Not recorded</span>';
                        }
                        return '<form method="post" class="flex flex-wrap gap-1" action="' . e(route('funds.accounts.opening', ['id' => $a['id']])) . '" data-confirm="Record this opening balance for ' . e($a['name']) . '?" data-confirm-button="Record" data-confirm-variant="primary">'
                            . csrf_field()
                            . '<label class="sr-only" for="ob-a-' . (int) $a['id'] . '">Amount</label><input class="form-input px-2 py-1 text-xs ob-amount" id="ob-a-' . (int) $a['id'] . '" type="number" name="amount" min="0.01" step="0.01" placeholder="' . e(currency_symbol()) . ' amount" required>'
                            . '<label class="sr-only" for="ob-d-' . (int) $a['id'] . '">As of date</label><input class="form-input px-2 py-1 text-xs ob-date" id="ob-d-' . (int) $a['id'] . '" type="date" name="txn_date" max="' . e($today) . '" required>'
                            . '<button class="btn btn-sm btn-primary" type="submit">Record</button></form>';
                    }],
                    ['key' => 'status', 'label' => 'Status', 'render' => static fn ($a) => (int) $a['is_active'] ? '<span class="badge badge-soft-success">Active</span>' : '<span class="badge badge-soft-neutral">Inactive</span>'],
                    $manage ? ['key' => 'actions', 'label' => '', 'align' => 'end', 'render' => static fn ($a) => '<div class="inline-flex gap-1"><a class="btn btn-sm btn-secondary" href="' . e(route('funds.accounts.edit', ['id' => $a['id']])) . '">Edit</a>'
                        . '<form method="post" action="' . e(route('funds.accounts.status', ['id' => $a['id']])) . '">' . csrf_field() . '<input type="hidden" name="active" value="' . ((int) $a['is_active'] ? '0' : '1') . '">'
                        . '<button class="btn btn-sm ' . ((int) $a['is_active'] ? 'btn-danger' : 'btn-primary') . '" type="submit">' . ((int) $a['is_active'] ? 'Deactivate' : 'Activate') . '</button></form></div>'] : null,
                ])),
                'rows' => $accounts,
            ]) ?>
        </div>
        <p class="mt-3 text-xs text-slate-500">Balance = money in − money out recorded in this system. Record each account's opening balance as of the day you start using the system (the workbook's COMPANY FUNDS opening of ₱377,278.58 needs its date, Q7). An account can be deactivated only when its balance is zero; accounts are never deleted.</p>
    </div>
    <?php if ($manage): ?>
    <div class="xl:col-span-4">
        <div class="card">
            <div class="card-header"><h2 class="section-title">Add an account</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e(route('funds.accounts.store')) ?>" novalidate>
                    <?= csrf_field() ?>
                    <?= View::component('form_field', ['name' => 'name', 'label' => 'Name', 'required' => true, 'help' => 'e.g. BDO Savings, GCash 0917, Petty cash', 'attrs' => ['maxlength' => 80]]) ?>
                    <?= View::component('form_select', ['name' => 'account_type', 'label' => 'Type', 'required' => true, 'options' => ['cash' => 'Cash', 'bank' => 'Bank', 'ewallet' => 'E-wallet (GCash, Maya)'], 'value' => 'bank']) ?>
                    <?= View::component('form_field', ['name' => 'account_last4', 'label' => 'Last 4 digits (optional)', 'help' => 'Never type the full account number.', 'attrs' => ['maxlength' => 4, 'inputmode' => 'numeric', 'pattern' => '[0-9]{4}']]) ?>
                    <button type="submit" class="btn btn-primary">Add account</button>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
