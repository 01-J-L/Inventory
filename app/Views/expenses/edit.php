<?php
use App\Core\View;

$id = (int) ($expense['id'] ?? 0);
$x = $expense;
$isPosted = ($x['status'] ?? '') === 'posted';
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Expense', 'fallbackRoute' => 'expenses.show', 'fallbackParams' => ['id' => $id]]) ?></div>
<div class="alert alert-info mb-4">Only the description and reference can be corrected. The amount, date, category, account and payment method are locked; reverse the expense if one of those is wrong.</div>
<form method="post" action="<?= e(route('expenses.update', ['id' => $id])) ?>" novalidate class="space-y-4">
    <?= csrf_field() ?><input type="hidden" name="_method" value="PUT">
    <div class="grid gap-4 xl:grid-cols-5">
        <div class="xl:col-span-3">
            <div class="card h-full">
                <div class="card-header"><h2 class="section-title">Editable details</h2></div>
                <div class="card-body">
                    <?= View::component('form_field', ['name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'value' => (string) ($x['description'] ?? ''),
                        'required' => true, 'help' => 'Say what the expense was for, e.g. "Electric bill, October".', 'attrs' => ['rows' => 3, 'maxlength' => 255]]) ?>
                    <?= View::component('form_field', ['name' => 'reference_no', 'label' => 'Transaction reference', 'value' => (string) ($x['reference_no'] ?? ''),
                        'help' => 'OR number, GCash or bank reference. Required for GCash, bank transfer and cheque.', 'attrs' => ['maxlength' => 60]]) ?>
                </div>
            </div>
        </div>
        <div class="xl:col-span-2">
            <div class="card">
                <div class="card-header"><h2 class="section-title">Recorded information</h2></div>
                <div class="card-body">
                    <dl class="details-list">
                        <dt>Expense</dt><dd>#<?= e($id) ?></dd>
                        <dt>Amount</dt><dd class="font-semibold text-slate-900"><?= e(peso($x['amount'])) ?></dd>
                        <dt>Status</dt><dd><span class="badge <?= e($isPosted ? 'badge-soft-success' : 'badge-soft-danger') ?>"><?= e($isPosted ? 'Posted' : 'Reversed') ?></span></dd>
                        <dt>Category</dt><dd><?= e($x['category_name']) ?></dd>
                        <dt>Transaction date</dt><dd><?= e(local_date($x['expense_date'])) ?></dd>
                        <dt>Payment method</dt><dd><?= e(method_label((string) $x['payment_method'])) ?></dd>
                        <dt>Paid from</dt><dd><a href="<?= e(route('funds.transactions', ['account' => $x['financial_account_id']])) ?>"><?= e($x['account_name']) ?></a></dd>
                        <dt>Recorded by</dt><dd><?= e($x['created_by_name']) ?>, <?= e(local_datetime($x['created_at'], 'M j, Y g:i A')) ?></dd>
                        <?php if (!empty($x['attachment_name'])): ?><dt>Document</dt><dd><?= e($x['attachment_name']) ?></dd><?php endif; ?>
                        <?php if (!$isPosted): ?>
                        <dt>Reversed</dt><dd><?= e(local_datetime($x['reversed_at'], 'M j, Y g:i A')) ?> by <?= e($x['reversed_by_name'] ?? '') ?></dd>
                        <dt>Reason</dt><dd><?= e($x['reversal_reason']) ?></dd>
                        <?php endif; ?>
                    </dl>
                </div>
            </div>
        </div>
    </div>
    <div class="flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary">Save changes</button>
        <a class="btn btn-secondary" href="<?= e(route('expenses.show', ['id' => $id])) ?>">Cancel</a>
    </div>
</form>
