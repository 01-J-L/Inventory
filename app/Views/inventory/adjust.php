<?php
/**
 * @var list<array<string, mixed>> $products
 * @var int $selected
 * @var list<array<string, mixed>> $recent
 */
use App\Core\View;
use App\Services\InventoryService;

$productId = (string) old('product_id', $selected ?: '');
$productError = field_error('product_id');
$productDescribedBy = trim(($productError ? 'field-product-id-error ' : '') . 'field-product-id-help');
$selectedProduct = null;
foreach ($products as $p) {
    if ((string) $p['id'] === $productId) {
        $selectedProduct = $p;
        break;
    }
}
$detailName = $selectedProduct === null ? 'No product selected' : (string) $selectedProduct['name'];
$detailSku = $selectedProduct === null ? '—' : (string) $selectedProduct['sku'];
$detailStock = $selectedProduct === null ? '—' : number_format((int) $selectedProduct['stock_qty']);
$detailUnit = $selectedProduct === null || trim((string) ($selectedProduct['unit'] ?? '')) === '' ? '—' : (string) $selectedProduct['unit'];
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Stock', 'fallbackRoute' => 'inventory.index']) ?></div>
<div class="grid gap-4 xl:grid-cols-2">
    <div>
        <div class="card">
            <div class="card-header"><h2 class="section-title">Record a stock adjustment</h2></div>
            <div class="card-body">
                <?php if ($products === []): ?>
                    <?= View::component('empty_state', ['title' => 'No products to adjust', 'text' => 'Register a product first.']) ?>
                <?php else: ?>
                <form method="post" action="<?= e(route('inventory.adjust.store')) ?>" novalidate
                      data-confirm="Record this stock adjustment? It cannot be edited or deleted afterwards." data-confirm-button="Record adjustment" data-confirm-variant="primary">
                    <?= csrf_field() ?>
                    <div class="mb-4">
                        <label class="form-label" for="field-product-id">Product <span class="text-red-600" aria-hidden="true">*</span></label>
                        <select class="form-select<?= $productError ? ' input-error' : '' ?>" id="field-product-id" name="product_id" required
                                <?= $productError ? 'aria-invalid="true" ' : '' ?>aria-describedby="<?= e($productDescribedBy) ?>">
                            <option value="">Choose a product</option>
                            <?php foreach ($products as $p): ?>
                                <option value="<?= e((string) $p['id']) ?>"
                                        data-name="<?= e((string) $p['name']) ?>"
                                        data-sku="<?= e((string) $p['sku']) ?>"
                                        data-stock="<?= e((int) $p['stock_qty']) ?>"
                                        data-unit="<?= e((string) ($p['unit'] ?? '')) ?>"
                                        <?= (string) $p['id'] === $productId ? 'selected' : '' ?>><?= e($p['sku'] . ' — ' . $p['name'] . ' (in stock: ' . number_format((int) $p['stock_qty']) . ')') ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($productError): ?><div class="form-error" id="field-product-id-error"><?= e($productError) ?></div><?php endif; ?>
                        <div class="form-help" id="field-product-id-help">Choose the product whose stock count changed.</div>
                    </div>
                    <div class="mb-4 rounded-xl border border-slate-200 p-3" id="adjust-product-detail">
                        <div class="text-sm font-semibold text-slate-900" id="adjust-detail-name"><?= e($detailName) ?></div>
                        <dl class="mt-1 grid grid-cols-2 gap-3 text-xs text-slate-500">
                            <div><dt class="font-semibold text-slate-700">SKU</dt><dd class="mb-0" id="adjust-detail-sku"><?= e($detailSku) ?></dd></div>
                            <div><dt class="font-semibold text-slate-700">Current stock</dt><dd class="mb-0" id="adjust-detail-stock"><?= e($detailStock) ?></dd></div>
                            <div><dt class="font-semibold text-slate-700">Unit of measurement</dt><dd class="mb-0" id="adjust-detail-unit"><?= e($detailUnit) ?></dd></div>
                        </dl>
                    </div>
                    <?= View::component('form_select', ['name' => 'type', 'label' => 'Adjustment type', 'required' => true, 'value' => 'adjustment_in', 'options' => [
                        'opening' => 'Opening stock (first count, only once per product)',
                        'adjustment_in' => 'Stock Increase — add found, returned or recounted units',
                        'adjustment_out' => 'Stock Decrease — remove damaged, expired, lost or recounted units',
                        'count' => 'Physical count — set stock to the quantity counted (records the variance)',
                    ]]) ?>
                    <div class="grid gap-x-4 sm:grid-cols-2">
                        <div><?= View::component('form_field', ['name' => 'qty', 'label' => 'Quantity', 'type' => 'number', 'required' => true, 'help' => 'Always a positive number of units. For a physical count, enter the quantity counted (0 allowed).', 'attrs' => ['min' => 0, 'step' => 1]]) ?></div>
                        <div id="unit-cost-row"><?= View::component('form_field', ['name' => 'unit_cost', 'label' => 'Unit cost (' . currency_symbol() . ')', 'type' => 'number', 'help' => 'Optional. Blank uses the current average cost.', 'attrs' => ['min' => 0, 'step' => '0.01']]) ?></div>
                    </div>
                    <div class="mb-4 rounded-xl border border-slate-200 p-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-sm font-semibold text-slate-900">Projected stock</span>
                            <output class="text-sm font-semibold text-slate-900" id="adjust-projected">—</output>
                            <span class="badge badge-soft-danger" id="adjust-negative-warning" hidden>Projected stock cannot be negative</span>
                        </div>
                        <div class="mt-1 text-xs text-slate-500" id="adjust-projection-formula">Choose a product and quantity.</div>
                    </div>
                    <?= View::component('form_field', ['name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'help' => 'Required. Say what happened, e.g. "3 bottles damaged in delivery".', 'attrs' => ['rows' => 2, 'maxlength' => 255]]) ?>
                    <button type="submit" class="btn btn-primary">Record adjustment</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <p class="mt-3 text-xs text-slate-500">Regular deliveries go through <strong>Stock-in</strong> (purchases), not here. Stock can never go below zero.</p>
    </div>
    <div>
        <div class="card h-full overflow-hidden">
            <div class="card-header"><h2 class="section-title">Recent adjustments</h2></div>
            <?= View::component('data_table', [
                'caption' => 'Recent adjustments',
                'empty' => 'No adjustments recorded yet.',
                'columns' => [
                    ['key' => 'created_at', 'label' => 'When', 'class' => 'whitespace-nowrap', 'render' => static fn ($m) => e(local_datetime($m['created_at'], 'M j, g:i A'))],
                    ['key' => 'product_name', 'label' => 'Product', 'render' => static fn ($m) => e($m['product_name']) . '<div class="mt-0.5 text-xs text-slate-500">' . e(InventoryService::MOVEMENT_LABELS[$m['movement_type']] ?? '') . '</div>'],
                    ['key' => 'qty_change', 'label' => 'Change', 'align' => 'end', 'render' => static fn ($m) => qty_change($m['qty_change'])],
                    ['key' => 'reason', 'label' => 'Reason / by', 'render' => static fn ($m) => e($m['reason'] ?? '') . '<div class="mt-0.5 text-xs text-slate-500">' . e($m['user_name']) . '</div>'],
                ],
                'rows' => array_slice($recent, 0, 10),
            ]) ?>
        </div>
    </div>
</div>
