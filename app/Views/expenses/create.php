<?php
/**
 * @var list<array<string, mixed>> $categories
 * @var list<array<string, mixed>> $accounts
 * @var array<string, string> $methods
 * @var string $today
 * @var string $formKey
 */
use App\Core\View;

$attachmentError = field_error('attachment');
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Expenses', 'fallbackRoute' => 'expenses.index']) ?></div>
<?php if ($categories === []): ?>
<div class="alert alert-warning mb-4">There are no expense categories yet. <a href="<?= e(route('expenses.categories')) ?>">Add the categories you use</a> (e.g. Rent, Utilities, Delivery), then come back.</div>
<?php endif; ?>
<form method="post" action="<?= e(route('expenses.store')) ?>" enctype="multipart/form-data" novalidate autocomplete="off"
      data-confirm="Record this expense? It is deducted from the account and cannot be edited afterwards, only reversed." data-confirm-button="Record expense" data-confirm-variant="primary" class="space-y-4">
    <?= csrf_field() ?>
    <input type="hidden" name="form_key" value="<?= e($formKey) ?>">
    <div class="card">
        <div class="card-header"><h2 class="section-title">Expense details</h2></div>
        <div class="card-body">
            <div class="grid gap-x-4 md:grid-cols-2">
                <div><?= View::component('form_select', ['name' => 'expense_category_id', 'label' => 'Category', 'required' => true, 'options' => array_column($categories, 'name', 'id'), 'placeholder' => 'Choose…']) ?></div>
                <div><?= View::component('form_field', ['name' => 'expense_date', 'label' => 'Transaction date', 'type' => 'date', 'required' => true, 'value' => $today, 'attrs' => ['max' => $today]]) ?></div>
            </div>
            <?= View::component('form_field', ['name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'required' => true,
                'help' => 'e.g. "Electric bill, October" or "Delivery to Batangas"', 'attrs' => ['rows' => 2, 'maxlength' => 255]]) ?>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h2 class="section-title">Payment</h2></div>
        <div class="card-body">
            <div class="grid gap-x-4 md:grid-cols-3">
                <div><?= View::component('form_field', ['name' => 'amount', 'label' => 'Amount (' . currency_symbol() . ')', 'type' => 'number', 'required' => true, 'attrs' => ['min' => '0.01', 'step' => '0.01', 'inputmode' => 'decimal']]) ?></div>
                <div><?= View::component('form_select', ['name' => 'payment_method', 'label' => 'Payment method', 'required' => true, 'options' => $methods, 'value' => 'cash']) ?></div>
                <div><?= View::component('form_select', ['name' => 'financial_account_id', 'label' => 'Paid from', 'required' => true, 'options' => array_column($accounts, 'name', 'id')]) ?></div>
            </div>
            <?= View::component('form_field', ['name' => 'reference_no', 'label' => 'Transaction reference', 'help' => 'OR number, GCash or bank reference. Required for GCash, bank transfer and cheque.', 'attrs' => ['maxlength' => 60]]) ?>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h2 class="section-title">Supporting document</h2></div>
        <div class="card-body">
            <div class="mb-4">
                <label class="form-label" for="field-attachment">Receipt or invoice <span class="font-normal text-slate-500">(optional)</span></label>
                <input class="form-input<?= $attachmentError ? ' input-error' : '' ?>" type="file" id="field-attachment" name="attachment"
                       accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp"<?= $attachmentError ? ' aria-invalid="true" aria-describedby="field-attachment-error field-attachment-help"' : ' aria-describedby="field-attachment-help"' ?>>
                <?php if ($attachmentError): ?><div class="form-error" id="field-attachment-error"><?= e($attachmentError) ?></div><?php endif; ?>
                <div class="form-help" id="field-attachment-help">Photo or scan of the receipt or invoice: PDF, JPG, PNG or WEBP, up to 5 MB. If the form comes back with an error, choose the file again.</div>
            </div>
        </div>
    </div>
    <div class="flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary"<?= $categories === [] ? ' disabled' : '' ?>>Record expense</button>
        <a class="btn btn-secondary" href="<?= e(route('expenses.index')) ?>">Cancel</a>
    </div>
</form>
