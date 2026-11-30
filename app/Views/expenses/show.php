<?php
/**
 * @var array<string, mixed> $expense @var bool $hasFile
 */
$x = $expense;
$id = (int) $x['id'];
$posted = $x['status'] === 'posted';
$manage = hasPermission('finance.manage');
$attachmentError = field_error('attachment');
$reasonError = field_error('reversal_reason');
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Expenses', 'fallbackRoute' => 'expenses.index']) ?></div>
<div class="mb-3 flex flex-wrap items-center gap-2">
    <?= $posted ? '<span class="badge badge-soft-success">Posted</span>' : '<span class="badge badge-soft-danger">Reversed</span>' ?>
    <?php if ($manage): ?><a class="btn btn-secondary ml-auto" href="<?= e(route('expenses.edit', ['id' => $id])) ?>">Edit details</a><?php endif; ?>
    <a class="btn btn-secondary<?= $manage ? '' : ' ml-auto' ?>" href="<?= e(route('expenses.index')) ?>">All expenses</a>
</div>
<?php if (!$posted): ?>
<div class="alert alert-info mb-4">Reversed on <?= e(local_datetime($x['reversed_at'], 'M j, Y g:i A')) ?> by <?= e($x['reversed_by_name'] ?? '') ?>. Reason: <?= e($x['reversal_reason']) ?>. The amount was returned to <?= e($x['account_name']) ?>.</div>
<?php endif; ?>
<div class="grid gap-4 xl:grid-cols-12">
    <div class="xl:col-span-7">
        <div class="card h-full"><div class="card-body">
            <div class="text-3xl font-bold<?= $posted ? '' : ' line-through text-slate-500' ?>"><?= e(peso($x['amount'])) ?></div>
            <p class="mb-3 text-xl"><?= e($x['description']) ?></p>
            <dl class="details-list">
                <dt>Category</dt><dd><?= e($x['category_name']) ?></dd>
                <dt>Transaction date</dt><dd><?= e(local_date($x['expense_date'])) ?></dd>
                <dt>Payment method</dt><dd><?= e(method_label($x['payment_method'])) ?></dd>
                <dt>Paid from</dt><dd><a href="<?= e(route('funds.transactions', ['account' => $x['financial_account_id']])) ?>"><?= e($x['account_name']) ?></a></dd>
                <dt>Reference</dt><dd><?= e($x['reference_no'] ?? '—') ?></dd>
                <dt>Recorded by</dt><dd><?= e($x['created_by_name']) ?>, <?= e(local_datetime($x['created_at'], 'M j, Y g:i A')) ?></dd>
            </dl>
        </div></div>
    </div>
    <div class="xl:col-span-5">
        <div class="card mb-4">
            <div class="card-header"><h2 class="section-title">Supporting document</h2></div>
            <div class="card-body">
                <?php if ($hasFile): ?>
                    <p class="mb-2">📎 <?= e($x['attachment_name']) ?></p>
                    <div class="flex flex-wrap gap-2">
                        <a class="btn btn-sm btn-primary" href="<?= e(route('expenses.document', ['id' => $id])) ?>" target="_blank" rel="noopener">Open</a>
                        <a class="btn btn-sm btn-secondary" href="<?= e(route('expenses.document', ['id' => $id])) ?>?download=1">Download</a>
                    </div>
                <?php else: ?>
                    <p class="mb-2 text-slate-500">No document attached.</p>
                <?php endif; ?>
                <?php if ($manage): ?>
                <form method="post" action="<?= e(route('expenses.document.store', ['id' => $id])) ?>" enctype="multipart/form-data" class="mt-4" novalidate>
                    <?= csrf_field() ?>
                    <label class="form-label" for="field-attachment"><?= $hasFile ? 'Replace with another file' : 'Attach a receipt or invoice' ?></label>
                    <div class="flex flex-wrap items-center gap-2">
                        <input class="form-input<?= $attachmentError ? ' input-error' : '' ?>" type="file" id="field-attachment" name="attachment"
                               accept=".pdf,.jpg,.jpeg,.png,.webp"<?= $attachmentError ? ' aria-invalid="true" aria-describedby="field-attachment-error field-attachment-help"' : ' aria-describedby="field-attachment-help"' ?> required>
                        <button class="btn btn-primary" type="submit">Upload</button>
                    </div>
                    <?php if ($attachmentError): ?><div class="form-error" id="field-attachment-error"><?= e($attachmentError) ?></div><?php endif; ?>
                    <div class="form-help" id="field-attachment-help">PDF, JPG, PNG or WEBP, up to 5 MB.</div>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($posted && $manage): ?>
        <div class="card border-red-200">
            <div class="card-header"><h2 class="section-title">Reverse this expense</h2></div>
            <div class="card-body">
                <p class="text-sm">If it was recorded by mistake. The amount goes back to <?= e($x['account_name']) ?>; the record is kept, marked reversed.</p>
                <form method="post" action="<?= e(route('expenses.reverse', ['id' => $id])) ?>" novalidate data-confirm="Reverse this <?= e(peso($x['amount'])) ?> expense?" data-confirm-button="Reverse expense">
                    <?= csrf_field() ?>
                    <label class="sr-only" for="field-reversal_reason">Reason</label>
                    <input class="form-input<?= $reasonError ? ' input-error' : '' ?>" id="field-reversal_reason" name="reversal_reason" placeholder="Reason, e.g. entered twice"<?= $reasonError ? ' aria-invalid="true" aria-describedby="field-reversal_reason-error"' : '' ?> required minlength="5" maxlength="500">
                    <?php if ($reasonError): ?><div class="form-error" id="field-reversal_reason-error"><?= e($reasonError) ?></div><?php endif; ?>
                    <button class="btn btn-danger mt-2" type="submit">Reverse expense</button>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
