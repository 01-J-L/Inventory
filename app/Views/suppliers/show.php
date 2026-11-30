<?php
/** @var array<string, mixed> $supplier @var list<array<string, mixed>> $products @var array<string, mixed>|null $purchaseSummary */
use App\Core\View;

$id = (int) $supplier['id'];
$active = $supplier['status'] === 'active';
?>
<div class="mb-4 flex flex-wrap items-center gap-2">
    <?= $active ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-neutral">Inactive</span>' ?>
    <?php if (hasPermission('purchases.manage') && $active): ?>
        <a class="btn btn-primary ms-auto" href="<?= e(route('purchases.create', ['supplier' => $id])) ?>"><?= icon('truck') ?>Record stock-in</a>
    <?php endif; ?>
    <?php if (hasPermission('items.manage')): ?>
    <div class="<?= hasPermission('purchases.manage') && $active ? '' : 'ms-auto ' ?>flex flex-wrap gap-2">
        <a class="btn btn-secondary" href="<?= e(route('suppliers.edit', ['id' => $id])) ?>"><?= icon('edit') ?>Edit</a>
        <form method="post" class="m-0" action="<?= e(route('suppliers.status', ['id' => $id])) ?>"
            <?= $active ? 'data-confirm="Deactivate this supplier? It will no longer be offered for new products or stock-in. History is kept." data-confirm-button="Deactivate"' : '' ?>>
            <?= csrf_field() ?><input type="hidden" name="status" value="<?= $active ? 'inactive' : 'active' ?>">
            <button class="btn <?= $active ? 'btn-danger' : 'btn-primary' ?>" type="submit"><?= $active ? 'Deactivate' : 'Activate' ?></button>
        </form>
    </div>
    <?php endif; ?>
</div>
<div class="grid gap-4 xl:grid-cols-5">
    <div class="xl:col-span-2">
        <div class="card h-full">
            <div class="card-header"><h2 class="section-title">Contact</h2></div>
            <div class="card-body">
                <dl class="details-list">
                    <dt>Contact person</dt><dd><?= e($supplier['contact_person'] ?? '—') ?></dd>
                    <dt>Phone</dt><dd><?= e($supplier['phone'] ?? '—') ?></dd>
                    <dt>Email</dt><dd><?= $supplier['email'] ? '<a class="font-semibold text-brand-700 hover:underline" href="mailto:' . e($supplier['email']) . '">' . e($supplier['email']) . '</a>' : '—' ?></dd>
                    <dt>Address</dt><dd><?= nl2br(e($supplier['address'] ?? '—')) ?></dd>
                    <dt>Notes</dt><dd><?= nl2br(e($supplier['notes'] ?? '—')) ?></dd>
                </dl>
            </div>
        </div>
    </div>
    <div class="xl:col-span-3">
        <div class="card h-full overflow-hidden">
            <div class="card-header"><h2 class="section-title">Products from this supplier</h2></div>
            <?= View::component('data_table', [
                'caption' => 'Products from this supplier',
                'empty' => 'No products list this supplier yet.',
                'columns' => [
                    ['key' => 'sku', 'label' => 'SKU', 'class' => 'whitespace-nowrap'],
                    ['key' => 'name', 'label' => 'Product', 'render' => static fn ($p) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('products.show', ['id' => $p['id']])) . '">' . e($p['name']) . '</a>'],
                    ['key' => 'cost_price', 'label' => 'Cost', 'align' => 'end', 'render' => static fn ($p) => e(money_or_dash($p['cost_price']))],
                    ['key' => 'stock_qty', 'label' => 'In stock', 'align' => 'end', 'render' => static fn ($p) => e(number_format((int) $p['stock_qty']))],
                    ['key' => 'status', 'label' => 'Status', 'render' => static fn ($p) => product_status_badge($p['status'])],
                ],
                'rows' => $products,
            ]) ?>
        </div>
    </div>
</div>

<?php if ($purchaseSummary !== null): $ps = $purchaseSummary; ?>
<div class="card mt-4 overflow-hidden">
    <div class="card-header">
        <h2 class="section-title">Purchases from this supplier</h2>
        <a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e(route('purchases.index', ['supplier' => $id])) ?>">All purchases</a>
    </div>
    <?php if (canSeeValuation()): ?>
    <div class="border-b border-slate-100 px-5 py-4">
        <dl class="details-list">
            <dt>Purchases</dt><dd><?= e(number_format($ps['purchases'])) ?> (not counting reversed)</dd>
            <dt>Total purchased</dt><dd><?= e(peso($ps['amount'])) ?></dd>
        </dl>
    </div>
    <?php endif; ?>
    <?= View::component('data_table', [
        'caption' => 'Recent purchases from this supplier',
        'empty' => 'No purchases from this supplier yet.',
        'columns' => array_values(array_filter([
            ['key' => 'po_number', 'label' => 'Reference', 'class' => 'whitespace-nowrap', 'render' => static fn ($r) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('purchases.show', ['id' => $r['id']])) . '">' . e($r['po_number']) . '</a>'],
            ['key' => 'purchase_date', 'label' => 'Date', 'class' => 'whitespace-nowrap', 'render' => static fn ($r) => e(local_date($r['purchase_date']))],
            ['key' => 'supplier_invoice_no', 'label' => 'Invoice', 'render' => static fn ($r) => e($r['supplier_invoice_no'] ?? '—')],
            ['key' => 'units', 'label' => 'Units', 'align' => 'end', 'render' => static fn ($r) => e(number_format((int) $r['units']))],
            canSeeValuation() ? ['key' => 'total', 'label' => 'Total', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['total']))] : null,
            ['key' => 'status', 'label' => 'Status', 'render' => static fn ($r) => purchase_status_badge($r['status'])],
        ])),
        'rows' => $ps['recent'],
    ]) ?>
</div>
<?php endif; ?>
