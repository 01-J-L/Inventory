<?php
/** @var list<array<string, mixed>> $accounts @var string $today */
use App\Core\View;

$options = [];
foreach ($accounts as $a) {
    $options[$a['id']] = $a['name'] . ' (' . peso($a['balance']) . ')';
}
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Funds', 'fallbackRoute' => 'funds.index']) ?></div>
<div class="card form-medium">
    <div class="card-body">
        <?php if (count($accounts) < 2): ?>
            <p>You need at least two active accounts to transfer. <a class="font-semibold text-brand-700 hover:underline" href="<?= e(route('funds.accounts')) ?>">Add an account</a>.</p>
        <?php else: ?>
        <form method="post" action="<?= e(route('funds.transfer.store')) ?>" novalidate
              data-confirm="Record this transfer?" data-confirm-button="Record transfer" data-confirm-variant="primary">
            <?= csrf_field() ?>
            <div class="grid gap-x-4 md:grid-cols-2">
                <div><?= View::component('form_select', ['name' => 'from_account_id', 'label' => 'From', 'required' => true, 'options' => $options, 'placeholder' => 'Choose…']) ?></div>
                <div><?= View::component('form_select', ['name' => 'to_account_id', 'label' => 'To', 'required' => true, 'options' => $options, 'placeholder' => 'Choose…']) ?></div>
            </div>
            <div class="grid gap-x-4 md:grid-cols-2">
                <div><?= View::component('form_field', ['name' => 'amount', 'label' => 'Amount (' . currency_symbol() . ')', 'type' => 'number', 'required' => true, 'attrs' => ['min' => '0.01', 'step' => '0.01', 'inputmode' => 'decimal']]) ?></div>
                <div><?= View::component('form_field', ['name' => 'txn_date', 'label' => 'Date', 'type' => 'date', 'required' => true, 'value' => $today, 'attrs' => ['max' => $today]]) ?></div>
            </div>
            <?= View::component('form_field', ['name' => 'description', 'label' => 'Note (optional)', 'help' => 'e.g. "Deposit of today\'s cash sales"', 'attrs' => ['maxlength' => 150]]) ?>
            <?= View::component('form_field', ['name' => 'reference_no', 'label' => 'Reference no. (optional)', 'help' => 'Deposit slip or transfer reference.', 'attrs' => ['maxlength' => 60]]) ?>
            <div class="flex gap-2">
                <button type="submit" class="btn btn-primary">Record transfer</button>
                <a class="btn btn-secondary" href="<?= e(route('funds.index')) ?>">Cancel</a>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>
<p class="mt-3 text-xs text-slate-500">A transfer moves money between your own accounts: it changes each account's balance, not the business total.</p>
