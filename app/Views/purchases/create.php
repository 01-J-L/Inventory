<?php
/**
 * Record stock-in. Works without JavaScript (fixed rows, totals computed on
 * save); with JavaScript, rows can be added/removed and totals update live.
 * The server recomputes every amount: nothing typed in the totals is trusted.
 *
 * @var string $formKey
 * @var list<array<string, mixed>> $suppliers
 * @var list<array<string, mixed>> $products
 * @var string $today
 * @var string $selectedSupplier
 */
use App\Core\View;

$oldItems = old('items', []);
$rows = is_array($oldItems) && $oldItems !== [] ? array_values(array_filter($oldItems, 'is_array')) : [];
$oldKeys = is_array($oldItems) ? array_keys(array_filter($oldItems, 'is_array')) : [];
while (count($rows) < 3) {
    $rows[] = [];
}
$formError = field_error('form');
$itemsError = field_error('items');

$productOptions = static function (string $selected) use ($products): string {
    $html = '<option value="">Choose a product…</option>';
    foreach ($products as $p) {
        $cost = $p['cost_price'] !== null ? (string) $p['cost_price'] : ((float) $p['avg_cost'] > 0 ? number_format((float) $p['avg_cost'], 2, '.', '') : '');
        $label = $p['sku'] . ' — ' . $p['name'] . ($p['status'] === 'draft' ? ' (draft)' : '') . ' · in stock ' . number_format((int) $p['stock_qty']);
        $html .= '<option value="' . e((string) $p['id']) . '" data-name="' . e((string) $p['name']) . '" data-sku="' . e((string) $p['sku']) . '"'
            . ' data-stock="' . e((int) $p['stock_qty']) . '" data-cost="' . e($cost) . '" data-unit="' . e((string) ($p['unit'] ?? '')) . '"'
            . ((string) $p['id'] === $selected ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    return $html;
};

$line = static function (int|string $i, array $row, bool $template = false) use ($productOptions): string {
    $err = static fn (string $f): ?string => $template ? null : field_error("items.{$i}.{$f}");
    $val = static fn (string $f): string => $template ? '' : (string) ($row[$f] ?? '');
    $cell = static function (string $input, ?string $error): string {
        return $input . ($error ? '<div class="form-error">' . e($error) . '</div>' : '');
    };
    $name = static fn (string $f): string => 'items[' . $i . '][' . $f . ']';
    $id = static fn (string $f): string => 'item-' . $i . '-' . $f;
    $out = '<tr class="po-line">';
    $out .= '<td data-label="Product"><label class="sr-only" for="' . e($id('product_id')) . '">Product</label>'
        . $cell('<select class="form-select po-product' . ($err('product_id') ? ' input-error' : '') . '" id="' . e($id('product_id')) . '" name="' . e($name('product_id')) . '">'
        . $productOptions($val('product_id')) . '</select>', $err('product_id')) . '</td>';
    $out .= '<td data-label="Current stock" class="text-right"><output class="po-current-stock font-semibold">—</output></td>';
    $out .= '<td data-label="Projected stock" class="text-right"><output class="po-projected-stock font-semibold">—</output></td>';
    foreach ([['qty', 'Qty', '1', 'numeric', '0'], ['unit_cost', 'Unit cost', '0.01', 'decimal', '0.00'], ['discount', 'Discount', '0.01', 'decimal', '0.00']] as [$f, $label, $step, $mode, $ph]) {
        $out .= '<td data-label="' . e($label) . '"><label class="sr-only" for="' . e($id($f)) . '">' . e($label) . '</label>'
            . $cell('<input type="number" min="0" step="' . $step . '" inputmode="' . $mode . '" placeholder="' . $ph . '" class="form-input text-right po-' . e(str_replace('_', '-', $f)) . ($err($f) ? ' input-error' : '')
            . '" id="' . e($id($f)) . '" name="' . e($name($f)) . '" value="' . e($val($f)) . '">', $err($f)) . '</td>';
    }
    $out .= '<td data-label="Line total" class="whitespace-nowrap text-right"><output class="po-line-total font-semibold">—</output></td>';
    $out .= '<td class="text-right"><button type="button" class="btn btn-danger btn-sm po-remove" aria-label="Remove this line">' . icon('x') . '</button></td>';
    return $out . '</tr>';
};
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Stock-in', 'fallbackRoute' => 'purchases.index']) ?></div>
<?php if ($formError): ?><div class="alert alert-danger mb-4"><?= e($formError) ?></div><?php endif; ?>
<?php if ($suppliers === []): ?>
    <div class="alert alert-warning mb-4">No active suppliers yet. <?php if (hasPermission('items.manage')): ?><a class="font-semibold underline" href="<?= e(route('suppliers.create')) ?>">Add a supplier</a> first.<?php else: ?>Ask an Owner or Warehouse user to add one.<?php endif; ?></div>
<?php endif; ?>

<form method="post" action="<?= e(route('purchases.store')) ?>" id="purchase-form" novalidate
      data-confirm="Save this stock-in? Stock will be added immediately, and the purchase cannot be edited afterwards (only reversed)." data-confirm-button="Save stock-in" data-confirm-variant="primary">
    <?= csrf_field() ?>
    <input type="hidden" name="idempotency_key" value="<?= e($formKey) ?>">

    <div class="card mb-4">
        <div class="card-header"><h2 class="section-title">Supplier and date</h2></div>
        <div class="card-body">
            <div class="grid gap-x-4 md:grid-cols-2 xl:grid-cols-4">
                <div class="xl:col-span-2"><?= View::component('form_select', ['name' => 'supplier_id', 'label' => 'Supplier', 'required' => true, 'placeholder' => 'Choose a supplier…',
                    'options' => array_column($suppliers, 'name', 'id'), 'value' => $selectedSupplier]) ?></div>
                <div><?= View::component('form_field', ['name' => 'purchase_date', 'label' => 'Purchase date', 'type' => 'date', 'required' => true, 'value' => $today,
                    'attrs' => ['max' => $today]]) ?></div>
                <div><?= View::component('form_field', ['name' => 'supplier_invoice_no', 'label' => 'Supplier invoice no.', 'attrs' => ['maxlength' => 60]]) ?></div>
                <div class="md:col-span-2 xl:col-span-4"><?= View::component('form_field', ['name' => 'remarks', 'label' => 'Remarks', 'attrs' => ['maxlength' => 500]]) ?></div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h2 class="section-title">Items received</h2>
            <?php if (hasPermission('items.manage')): ?><a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e(route('products.create')) ?>">Product not listed? Register it first</a><?php endif; ?>
        </div>
        <?php if ($itemsError): ?><div class="alert alert-danger mx-5 mt-4"><?= e($itemsError) ?></div><?php endif; ?>
        <div class="table-wrap">
            <table class="table app-table po-lines">
                <caption class="sr-only">Items received</caption>
                <thead><tr>
                    <th class="col-product">Product</th><th class="text-right">Current stock</th><th class="text-right">Projected stock</th><th class="text-right col-qty">Qty</th>
                    <th class="text-right col-money">Unit cost (<?= e(currency_symbol()) ?>)</th><th class="text-right col-money">Discount (<?= e(currency_symbol()) ?>)</th>
                    <th class="text-right col-money">Line total</th><th class="col-remove"><span class="sr-only">Remove</span></th>
                </tr></thead>
                <tbody id="po-lines-body">
                <?php foreach ($rows as $n => $row): ?>
                    <?= $line($oldKeys[$n] ?? $n, $row) ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <template id="po-line-template"><?= $line('__I__', [], true) ?></template>
        <div class="card-body">
            <div class="flex flex-wrap justify-between gap-4">
                <button type="button" class="btn btn-secondary self-start" id="po-add-line" hidden><?= icon('plus') ?>Add line</button>
                <dl class="po-totals mb-0">
                    <dt>Subtotal</dt><dd><output id="po-subtotal">—</output></dd>
                    <dt><label for="field-discount">Purchase discount (<?= e(currency_symbol()) ?>)</label></dt>
                    <dd><input type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" class="form-input text-right<?= field_error('discount') ? ' input-error' : '' ?>"
                               id="field-discount" name="discount" value="<?= e((string) old('discount', '')) ?>">
                        <?php if (field_error('discount')): ?><div class="form-error"><?= e(field_error('discount')) ?></div><?php endif; ?></dd>
                    <dt class="text-lg">Total</dt><dd class="text-lg font-bold"><output id="po-total">—</output></dd>
                </dl>
            </div>
            <p class="mt-4 text-xs text-slate-500">Line total = qty × unit cost − discount. The whole-purchase discount is shared across the lines when the average cost is updated. All amounts are recalculated when you save.</p>
        </div>
    </div>

    <div class="mt-4 flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary"<?= $suppliers === [] ? ' disabled' : '' ?>>Save stock-in</button>
        <a class="btn btn-secondary" href="<?= e(route('purchases.index')) ?>">Cancel</a>
    </div>
</form>
