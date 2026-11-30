<?php
/** @var list<array<string, mixed>> $accounts @var string $today */
use App\Core\View;
use App\Services\FinanceService;

$kinds = array_map(static fn ($k) => $k[3], FinanceService::ENTRY_KINDS);
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Funds', 'fallbackRoute' => 'funds.index']) ?></div>
<div class="card form-medium">
    <div class="card-body">
        <form method="post" action="<?= e(route('funds.entry.store')) ?>" novalidate
              data-confirm="Record this entry? It cannot be edited afterwards, only reversed." data-confirm-button="Record entry" data-confirm-variant="primary">
            <?= csrf_field() ?>
            <?= View::component('form_select', ['name' => 'kind', 'label' => 'What is this?', 'required' => true, 'options' => $kinds, 'placeholder' => 'Choose…']) ?>
            <div class="grid gap-x-4 md:grid-cols-12">
                <div class="md:col-span-6"><?= View::component('form_select', ['name' => 'financial_account_id', 'label' => 'Account', 'required' => true,
                    'options' => array_column($accounts, 'name', 'id'), 'placeholder' => count($accounts) === 1 ? null : 'Choose…']) ?></div>
                <div class="md:col-span-3"><?= View::component('form_field', ['name' => 'amount', 'label' => 'Amount (' . currency_symbol() . ')', 'type' => 'number', 'required' => true, 'attrs' => ['min' => '0.01', 'step' => '0.01', 'inputmode' => 'decimal']]) ?></div>
                <div class="md:col-span-3"><?= View::component('form_field', ['name' => 'txn_date', 'label' => 'Date', 'type' => 'date', 'required' => true, 'value' => $today, 'attrs' => ['max' => $today]]) ?></div>
            </div>
            <?= View::component('form_field', ['name' => 'description', 'label' => 'Description', 'required' => true, 'help' => 'Say what it is, e.g. "Owner capital for November stock" or "Cash count short".', 'attrs' => ['maxlength' => 200]]) ?>
            <?= View::component('form_field', ['name' => 'reference_no', 'label' => 'Reference no. (optional)', 'attrs' => ['maxlength' => 60]]) ?>
            <div class="flex gap-2">
                <button type="submit" class="btn btn-primary">Record entry</button>
                <a class="btn btn-secondary" href="<?= e(route('funds.index')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
<p class="mt-3 text-xs text-slate-500">Sales, distributor payments, supplier payments and expenses record their own money entries. Use this page only for money that has no other document.</p>
