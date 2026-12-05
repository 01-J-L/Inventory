<?php
/**
 * One purchase: the printable stock-in record and the reversal action.
 *
 * @var array<string, mixed> $purchase
 * @var list<array<string, mixed>> $items
 */
use App\Core\View;
use App\Support\Money;

$p = $purchase;
$id = (int) $p['id'];
$completed = $p['status'] === 'completed';
$money = canSeeValuation();
$units = array_sum(array_map(static fn ($i) => (int) $i['qty'], $items));
?>
<div class="no-print mb-4 flex flex-wrap items-center gap-2">
    <?= purchase_status_badge($p['status']) ?>
    <div class="ms-auto flex flex-wrap gap-2">
        <a class="btn btn-secondary" href="<?= e(route('purchases.index')) ?>">All purchases</a>
        <button type="button" class="btn btn-primary" data-print><?= icon('printer') ?>Print</button>
    </div>
</div>

<?php if (!$completed): ?>
<div class="alert alert-warning mb-4">
    <div><strong>Reversed</strong> on <?= e(local_datetime($p['reversed_at'], 'M j, Y g:i A')) ?> by <?= e($p['reversed_by_name'] ?? '') ?>.
    Reason: <?= e($p['reversal_reason']) ?>. The received stock was taken back out.</div>
</div>
<?php endif; ?>

<div class="card purchase-doc">
    <div class="card-body">
        <div class="mb-6 flex flex-wrap justify-between gap-4">
            <div>
                <div class="print-only text-lg font-bold"><?= e(config('app.name')) ?></div>
                <h2 class="text-xl font-bold text-slate-900">Stock-in record <?= e($p['po_number']) ?></h2>
                <div class="mt-1 text-sm text-slate-500">Purchase date: <?= e(local_date($p['purchase_date'])) ?></div>
                <?php if (!$completed): ?><div class="print-only mt-1 font-bold uppercase text-red-600">Reversed: not valid</div><?php endif; ?>
            </div>
            <dl class="details-list mb-0">
                <dt>Supplier</dt><dd><a class="font-semibold text-brand-700 hover:underline" href="<?= e(route('suppliers.show', ['id' => $p['supplier_id']])) ?>"><?= e($p['supplier_name']) ?></a></dd>
                <?php if ($p['supplier_contact'] || $p['supplier_phone']): ?><dt>Contact</dt><dd><?= e(trim(($p['supplier_contact'] ?? '') . ' ' . ($p['supplier_phone'] ?? ''))) ?></dd><?php endif; ?>
                <dt>Supplier invoice</dt><dd><?= e($p['supplier_invoice_no'] ?? '—') ?></dd>
                <dt>Recorded by</dt><dd><?= e($p['created_by_name']) ?>, <?= e(local_datetime($p['created_at'], 'M j, Y g:i A')) ?></dd>
            </dl>
        </div>

        <div class="table-wrap">
            <table class="table app-table">
                <caption class="sr-only">Items received</caption>
                <thead><tr>
                    <th>#</th><th>Product</th><th class="text-right">Qty</th><th class="text-right">Unit cost</th><th class="text-right">Discount</th><th class="text-right">Line total</th>
                    <?php if ($money): ?><th class="text-right no-print">Cost per unit after discounts</th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($items as $n => $i): ?>
                    <tr>
                        <td data-label="#"><div class="cell"><?= $n + 1 ?></div></td>
                        <td data-label="Product"><div class="cell"><a class="font-semibold text-brand-700 hover:underline" href="<?= e(route('products.show', ['id' => $i['product_id']])) ?>"><?= e($i['product_name']) ?></a>
                            <div class="mt-0.5 text-xs text-slate-500"><?= e($i['sku']) ?><?php if (isset($i['current_product_name']) && $i['current_product_name'] !== $i['product_name']): ?> · now named <?= e($i['current_product_name']) ?><?php endif; ?></div></div></td>
                        <td data-label="Qty" class="whitespace-nowrap text-right"><div class="cell"><?= e(number_format((int) $i['qty'])) ?> <span class="text-xs text-slate-500"><?= e($i['unit'] ?? '') ?></span></div></td>
                        <td data-label="Unit cost" class="whitespace-nowrap text-right"><div class="cell"><?= e(peso($i['unit_cost'])) ?></div></td>
                        <td data-label="Discount" class="whitespace-nowrap text-right"><div class="cell"><?= (float) $i['discount'] > 0 ? e(peso($i['discount'])) : '—' ?></div></td>
                        <td data-label="Line total" class="whitespace-nowrap text-right font-semibold"><div class="cell"><?= e(peso($i['line_total'])) ?></div></td>
                        <?php if ($money): ?><td data-label="Cost per unit after discounts" class="no-print whitespace-nowrap text-right"><div class="cell"><?= $i['effective_cost'] !== null ? e(peso($i['effective_cost'])) : '—' ?></div></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="mt-4 flex flex-wrap justify-between gap-4">
            <div class="text-xs text-slate-500">
                <?= e(number_format($units)) ?> units on <?= count($items) ?> line<?= count($items) === 1 ? '' : 's' ?>.
                <?php if ($p['remarks']): ?><div class="mt-1">Remarks: <?= e($p['remarks']) ?></div><?php endif; ?>
            </div>
            <dl class="po-totals mb-0">
                <dt>Subtotal</dt><dd><?= e(peso($p['subtotal'])) ?></dd>
                <?php if ((float) $p['discount'] > 0): ?><dt>Purchase discount</dt><dd>− <?= e(peso($p['discount'])) ?></dd><?php endif; ?>
                <dt class="text-lg">Total</dt><dd class="text-lg font-bold"><?= e(peso($p['total'])) ?></dd>
            </dl>
        </div>
        <div class="print-only mt-12 text-sm">
            <div class="grid grid-cols-2 gap-6">
                <div>Received by: ______________________</div>
                <div>Checked by: ______________________</div>
            </div>
            <div class="mt-4 text-slate-500">Printed <?= e(now_local()->format('M j, Y g:i A')) ?> by <?= e(currentUser()['full_name'] ?? '') ?></div>
        </div>
    </div>
</div>

<?php if ($completed && hasPermission('purchases.manage')): ?>
<div class="no-print card mt-4 border-red-200">
    <div class="card-header"><h2 class="section-title">Reverse this purchase</h2></div>
    <div class="card-body">
        <?php if (Money::toCents((string) $p['amount_paid']) > 0): ?>
        <p class="mb-0 text-sm text-slate-600">This purchase has supplier payments recorded, so it cannot be reversed here. History is kept.</p>
        <?php else: ?>
        <p class="mb-3 text-sm text-slate-600">Use this if the purchase was entered by mistake. The received stock is taken back out and the record is kept, marked as reversed.</p>
        <form method="post" action="<?= e(route('purchases.reverse', ['id' => $id])) ?>" class="flex flex-wrap items-start gap-2" novalidate
              data-confirm="Reverse <?= e($p['po_number']) ?>? <?= e(number_format($units)) ?> units will be removed from stock. This cannot be undone." data-confirm-button="Reverse purchase">
            <?= csrf_field() ?>
            <div class="min-w-64 flex-1">
                <label class="sr-only" for="field-reversal_reason">Reason</label>
                <input class="form-input<?= field_error('reversal_reason') ? ' input-error' : '' ?>" id="field-reversal_reason" name="reversal_reason" required minlength="5" maxlength="500"
                       placeholder="Reason, e.g. entered twice, wrong supplier" value="<?= e((string) old('reversal_reason', '')) ?>">
                <?php if (field_error('reversal_reason')): ?><div class="form-error"><?= e(field_error('reversal_reason')) ?></div><?php endif; ?>
            </div>
            <button type="submit" class="btn btn-danger">Reverse purchase</button>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
