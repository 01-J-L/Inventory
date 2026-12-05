<?php
/**
 * Register / edit a product.
 *
 * @var array<string, mixed> $product  existing row, or defaults for a new one
 * @var string|null $nextSku
 * @var list<array<string, mixed>> $categories
 * @var list<array<string, mixed>> $suppliers
 */
use App\Core\View;

$editing = isset($product['id']);
$v = static fn (string $k): string => (string) ($product[$k] ?? '');
$categoryOptions = array_column($categories, 'name', 'id');
if ($editing && $product['category_id'] && !isset($categoryOptions[$product['category_id']])) {
    $categoryOptions[$product['category_id']] = ($product['category_name'] ?? 'Current') . ' (inactive)';
}
$supplierOptions = array_column($suppliers, 'name', 'id');
if ($editing && $product['supplier_id'] && !isset($supplierOptions[$product['supplier_id']])) {
    $supplierOptions[$product['supplier_id']] = ($product['supplier_name'] ?? 'Current') . ' (inactive)';
}
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Products', 'fallbackRoute' => 'products.index']) ?></div>
<form method="post" action="<?= e($editing ? route('products.update', ['id' => $product['id']]) : route('products.store')) ?>" novalidate>
    <?= csrf_field() ?>
    <?php if ($editing): ?><input type="hidden" name="_method" value="PUT"><?php endif; ?>
    <div class="grid gap-4 xl:grid-cols-5">
        <div class="xl:col-span-3">
            <div class="card h-full">
                <div class="card-header"><h2 class="section-title">Product details</h2></div>
                <div class="card-body">
                    <?= View::component('form_field', ['name' => 'name', 'label' => 'Product name', 'value' => $v('name'), 'required' => true, 'attrs' => ['maxlength' => 150]]) ?>
                    <div class="grid gap-x-4 md:grid-cols-2">
                        <div><?= View::component('form_field', ['name' => 'sku', 'label' => 'SKU', 'value' => $v('sku'),
                            'help' => $editing ? 'Unique code for this product.' : 'Leave blank to use ' . $nextSku . '.', 'attrs' => ['maxlength' => 40, 'placeholder' => (string) $nextSku]]) ?></div>
                        <div><?= View::component('form_field', ['name' => 'barcode', 'label' => 'Barcode', 'value' => $v('barcode'),
                            'help' => 'Optional. Scan it or type the number printed under the bars.', 'attrs' => ['maxlength' => 64, 'inputmode' => 'numeric']]) ?></div>
                    </div>
                    <div class="grid gap-x-4 md:grid-cols-2">
                        <div><?= View::component('form_select', ['name' => 'category_id', 'label' => 'Category', 'options' => $categoryOptions, 'value' => $v('category_id'),
                            'placeholder' => 'No category', 'help' => $categoryOptions === [] ? 'Add categories under Inventory → Categories.' : null]) ?></div>
                        <div><?= View::component('form_select', ['name' => 'supplier_id', 'label' => 'Usual supplier', 'options' => $supplierOptions, 'value' => $v('supplier_id'),
                            'placeholder' => 'Not set', 'help' => $supplierOptions === [] ? 'Add suppliers under Inventory → Suppliers.' : null]) ?></div>
                    </div>
                    <?= View::component('form_field', ['name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'value' => $v('description'), 'attrs' => ['rows' => 3, 'maxlength' => 2000]]) ?>
                </div>
            </div>
        </div>
        <div class="space-y-4 xl:col-span-2">
            <div class="card">
                <div class="card-header"><h2 class="section-title">Price and unit</h2></div>
                <div class="card-body">
                    <?= View::component('form_field', ['name' => 'unit', 'label' => 'Unit of measurement', 'value' => $v('unit'),
                        'help' => 'How it is counted and sold, e.g. bottle, pack, piece, box.', 'attrs' => ['maxlength' => 20, 'list' => 'unit-options']]) ?>
                    <datalist id="unit-options"><option value="bottle"><option value="pack"><option value="piece"><option value="box"><option value="sachet"><option value="liter"><option value="bundle"></datalist>
                    <div class="grid grid-cols-2 gap-x-4">
                        <div><?= View::component('form_field', ['name' => 'cost_price', 'label' => 'Cost price (' . currency_symbol() . ')', 'type' => 'number', 'value' => $v('cost_price'),
                            'attrs' => ['min' => 0, 'step' => '0.01', 'inputmode' => 'decimal']]) ?></div>
                        <div><?= View::component('form_field', ['name' => 'selling_price', 'label' => 'Selling price (' . currency_symbol() . ')', 'type' => 'number', 'value' => $v('selling_price'),
                            'attrs' => ['min' => 0, 'step' => '0.01', 'inputmode' => 'decimal']]) ?></div>
                    </div>
                    <p class="-mt-2 text-xs text-slate-500">Cost price is the supplier's price per unit. Stock-in updates the average cost automatically.</p>
                    <?php if (!empty($product['id'])): ?>
                        <?= View::component('form_field', ['name' => 'change_reason', 'label' => 'Reason for a price or cost change (optional)', 'value' => $v('change_reason'),
                            'help' => 'Saved in the price history. New prices apply to new sales only; past sales keep their recorded price and cost.', 'attrs' => ['maxlength' => 255]]) ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><h2 class="section-title">Stock and status</h2></div>
                <div class="card-body">
                    <?= View::component('form_field', ['name' => 'reorder_level', 'label' => 'Minimum stock level', 'type' => 'number', 'value' => $v('reorder_level'), 'required' => true,
                        'help' => 'Shown as "Low stock" when stock falls to this number or below.', 'attrs' => ['min' => 0, 'step' => 1]]) ?>
                    <?= View::component('form_select', ['name' => 'status', 'label' => 'Status', 'value' => $v('status'), 'required' => true,
                        'options' => ['draft' => 'Draft (not yet sellable)', 'active' => 'Active (can be sold)', 'inactive' => 'Inactive (archived)'],
                        'help' => 'Active needs a unit, cost price and selling price.']) ?>
                    <?php if (!$editing): ?>
                        <p class="mb-0 text-xs text-slate-500">New products start with zero stock. Add stock through Stock-in, or an Owner/Admin records the opening count under Inventory → Adjust stock.</p>
                    <?php else: ?>
                        <p class="mb-0 text-xs text-slate-500">Current stock: <strong class="text-slate-700"><?= e(number_format((int) $product['stock_qty'])) ?></strong>. It changes only through stock-in, sales and adjustments.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="mt-4 flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary"><?= $editing ? 'Save changes' : 'Register product' ?></button>
        <a class="btn btn-secondary" href="<?= e($editing ? route('products.show', ['id' => $product['id']]) : route('products.index')) ?>">Cancel</a>
    </div>
</form>
