<?php
/**
 * @var list<array<string, mixed>> $accounts
 * @var list<array<string, mixed>> $suppliers
 * @var list<array<string, mixed>> $deposits
 * @var array<string, string> $methods
 * @var string $today
 */
use App\Core\View;

$manage = hasPermission('finance.manage');
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Funds', 'fallbackRoute' => 'funds.index']) ?></div>
<div class="grid gap-4 xl:grid-cols-12">
    <?php if ($manage): ?>
    <div class="xl:col-span-5">
        <div class="card">
            <div class="card-header"><h2 class="section-title">Record a deposit to a supplier</h2></div>
            <div class="card-body">
                <p class="mb-3 text-xs text-slate-500">Money paid to a supplier ahead of or apart from a specific purchase (the workbook's "BALANCE TO SUPPLIER"). It reduces what you owe that supplier. To pay a specific purchase, use the purchase's page.</p>
                <?php if ($suppliers === [] || $accounts === []): ?>
                    <p>You need an active supplier and an active account first.</p>
                <?php else: ?>
                <form method="post" action="<?= e(route('funds.deposit.store')) ?>" novalidate
                      data-confirm="Record this supplier deposit? It is deducted from the account." data-confirm-button="Record deposit" data-confirm-variant="primary">
                    <?= csrf_field() ?>
                    <?= View::component('form_select', ['name' => 'supplier_id', 'label' => 'Supplier', 'required' => true, 'options' => array_column($suppliers, 'name', 'id'), 'placeholder' => 'Choose…']) ?>
                    <div class="grid gap-x-4 sm:grid-cols-2">
                        <div><?= View::component('form_field', ['name' => 'amount', 'label' => 'Amount (' . currency_symbol() . ')', 'type' => 'number', 'required' => true, 'attrs' => ['min' => '0.01', 'step' => '0.01']]) ?></div>
                        <div><?= View::component('form_field', ['name' => 'payment_date', 'label' => 'Date', 'type' => 'date', 'required' => true, 'value' => $today, 'attrs' => ['max' => $today]]) ?></div>
                    </div>
                    <div class="grid gap-x-4 sm:grid-cols-2">
                        <div><?= View::component('form_select', ['name' => 'financial_account_id', 'label' => 'Paid from', 'required' => true, 'options' => array_column($accounts, 'name', 'id')]) ?></div>
                        <div><?= View::component('form_select', ['name' => 'payment_method', 'label' => 'Method', 'required' => true, 'options' => $methods, 'value' => 'bank_transfer']) ?></div>
                    </div>
                    <?= View::component('form_field', ['name' => 'reference_no', 'label' => 'Reference no.', 'help' => 'Required for GCash, bank transfer and cheque.', 'attrs' => ['maxlength' => 60]]) ?>
                    <?= View::component('form_field', ['name' => 'remarks', 'label' => 'Remarks', 'attrs' => ['maxlength' => 255]]) ?>
                    <button type="submit" class="btn btn-primary">Record deposit</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <div class="<?= $manage ? 'xl:col-span-7' : 'xl:col-span-12' ?>">
        <div class="card">
            <div class="card-header"><h2 class="section-title">Recent supplier deposits</h2></div>
            <?php if ($deposits === []): ?>
                <div class="card-body text-slate-500">No supplier deposits recorded.</div>
            <?php else: ?>
            <ul class="divide-y divide-slate-100">
                <?php foreach ($deposits as $d): ?>
                <li class="px-5 py-3">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="text-sm">
                            <span class="font-semibold<?= $d['status'] === 'reversed' ? ' line-through text-slate-500' : '' ?>"><?= e(peso($d['amount'])) ?></span>
                            to <a class="font-semibold text-brand-700 hover:underline" href="<?= e(route('suppliers.show', ['id' => $d['supplier_id']])) ?>"><?= e($d['supplier_name']) ?></a> · <?= e(local_date($d['payment_date'])) ?>
                            <div class="mt-0.5 text-xs text-slate-500"><?= e(method_label($d['payment_method'])) ?> from <?= e($d['account_name']) ?><?= $d['reference_no'] ? ' · Ref. ' . e($d['reference_no']) : '' ?> · by <?= e($d['created_by_name']) ?></div>
                            <?php if ($d['status'] === 'reversed'): ?><div class="mt-0.5 text-xs text-red-600">Reversed: <?= e($d['reversal_reason']) ?></div><?php endif; ?>
                        </div>
                        <?php if ($manage && $d['status'] === 'posted'): ?>
                        <form method="post" class="flex items-start gap-1" action="<?= e(route('funds.deposit.reverse', ['id' => $d['id']])) ?>"
                              data-confirm="Reverse this <?= e(peso($d['amount'])) ?> deposit? The money goes back into <?= e($d['account_name']) ?>." data-confirm-button="Reverse">
                            <?= csrf_field() ?>
                            <label class="sr-only" for="dr-<?= (int) $d['id'] ?>">Reason</label>
                            <input class="form-input text-xs" id="dr-<?= (int) $d['id'] ?>" name="reversal_reason" placeholder="Reason" required minlength="5" maxlength="200">
                            <button class="btn btn-sm btn-secondary" type="submit">Reverse</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
    </div>
</div>
