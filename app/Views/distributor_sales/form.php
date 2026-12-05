<?php
/**
 * Record a distributor downstream sale (0011): a sale a registered distributor
 * made to ITS OWN customer, from stock it bought from Naturganic. Naturganic
 * staff encode it on the distributor's behalf: "Sold by" is the distributor's
 * seller, the signed-in user is kept as the encoder.
 *
 * Works without JavaScript (fixed rows; the server checks stock and recomputes
 * every amount). With JavaScript (distributor_sale.js) the product lists show
 * only the chosen distributor's stock, prices default to the suggested retail
 * price, and totals update live.
 *
 * @var list<array<string, mixed>> $distributors
 * @var list<array<string, mixed>> $stock  distributor_id, product_id, qty, avg_cost, sku, name, unit, selling_price
 * @var string $formKey
 * @var array<string, string> $methods
 * @var string $selected
 */
use App\Core\View;

$oldItems = old('items', []);
$rows = is_array($oldItems) && $oldItems !== [] ? array_values(array_filter($oldItems, 'is_array')) : [];
$oldKeys = is_array($oldItems) ? array_keys(array_filter($oldItems, 'is_array')) : [];
while (count($rows) < 3) {
    $rows[] = [];
}
$selectedDistributor = (string) old('distributor_id', $selected);
$distNames = array_column($distributors, 'name', 'id');
$showCost = canSeeMargins();

$productOptions = static function (string $selectedProduct) use ($stock, $distNames, $selectedDistributor, $showCost): string {
    $html = '<option value="">Choose a product…</option>';
    $byDist = [];
    foreach ($stock as $s) {
        $byDist[(int) $s['distributor_id']][] = $s;
    }
    foreach ($byDist as $did => $list) {
        if (!isset($distNames[$did])) {
            continue;
        }
        $html .= '<optgroup label="' . e($distNames[$did]) . '" data-distributor="' . $did . '">';
        foreach ($list as $s) {
            $label = $s['name'] . ' (' . $s['sku'] . ') · ' . number_format((int) $s['qty']) . ' held';
            $isSel = (string) $s['product_id'] === $selectedProduct && (string) $did === $selectedDistributor;
            $html .= '<option value="' . (int) $s['product_id'] . '" data-distributor="' . $did . '" data-held="' . (int) $s['qty'] . '"'
                . ' data-srp="' . e((string) ($s['selling_price'] ?? '')) . '"' . ($showCost ? ' data-cost="' . e((string) $s['avg_cost']) . '"' : '')
                . ' data-unit="' . e((string) ($s['unit'] ?? '')) . '"' . ($isSel ? ' selected' : '') . '>' . e($label) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
};

$line = static function (int|string $i, array $row, bool $template = false) use ($productOptions): string {
    $err = static fn (string $f): ?string => $template ? null : field_error("items.{$i}.{$f}");
    $val = static fn (string $f): string => $template ? '' : (string) ($row[$f] ?? '');
    $cell = static fn (string $input, ?string $error): string => $input . ($error ? '<div class="form-error">' . e($error) . '</div>' : '');
    $name = static fn (string $f): string => 'items[' . $i . '][' . $f . ']';
    $id = static fn (string $f): string => 'ds-item-' . $i . '-' . $f;
    $out = '<tr class="ds-line">';
    $out .= '<td data-label="Product"><label class="sr-only" for="' . e($id('product_id')) . '">Product</label>'
        . $cell('<select class="form-select ds-product' . ($err('product_id') ? ' input-error' : '') . '" id="' . e($id('product_id')) . '" name="' . e($name('product_id')) . '">'
        . $productOptions($val('product_id')) . '</select>', $err('product_id')) . '</td>';
    $out .= '<td data-label="Held" class="text-right"><output class="ds-held font-semibold">—</output></td>';
    foreach ([['qty', 'Qty', '1', 'numeric', '0'], ['unit_price', 'Selling price', '0.01', 'decimal', '0.00'], ['discount', 'Discount', '0.01', 'decimal', '0.00']] as [$f, $label, $step, $mode, $ph]) {
        $out .= '<td data-label="' . e($label) . '"><label class="sr-only" for="' . e($id($f)) . '">' . e($label) . '</label>'
            . $cell('<input type="number" min="0" step="' . $step . '" inputmode="' . $mode . '" placeholder="' . $ph . '" class="form-input text-right ds-' . e(str_replace('_', '-', $f))
            . ($err($f) ? ' input-error' : '') . '" id="' . e($id($f)) . '" name="' . e($name($f)) . '" value="' . e($val($f)) . '">', $err($f)) . '</td>';
    }
    $out .= '<td data-label="Line total" class="whitespace-nowrap text-right"><output class="ds-line-total font-semibold">—</output></td>';
    $out .= '<td class="text-right"><button type="button" class="btn btn-danger btn-sm ds-remove" aria-label="Remove this line">' . icon('x') . '</button></td>';
    return $out . '</tr>';
};
$formError = field_error('form');
$itemsError = field_error('items');
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Distributor sales', 'fallbackRoute' => 'distributor_sales.index']) ?></div>

<div class="alert alert-info mb-4"><div>
    You are recording a sale that a <strong>distributor</strong> made to its own customer. It is <strong>not a <?= e(business_name()) ?> sale</strong>:
    only the distributor's stock goes down, and the money collected belongs to the distributor. To sell <?= e(business_name()) ?> stock to a distributor, use the
    <?php if (route_exists('pos.index') && hasPermission('sales.create')): ?><a class="font-semibold underline" href="<?= e(route('pos.index')) ?>">Point of sale</a><?php else: ?>Point of sale<?php endif; ?>.</div>
</div>
<?php if ($formError): ?><div class="alert alert-danger mb-4"><div><?= e($formError) ?></div></div><?php endif; ?>
<?php if ($distributors === [] || $stock === []): ?>
    <div class="alert alert-warning mb-4"><div>
        <?= $distributors === [] ? 'There are no active registered distributors.' : 'No distributor holds any stock yet.' ?>
        A distributor's stock comes only from what it buys from <?= e(business_name()) ?> at the Point of sale.
    </div></div>
<?php endif; ?>

<form method="post" action="<?= e(route('distributor_sales.store')) ?>" id="ds-form" novalidate
      data-confirm="Save this distributor sale? The distributor's stock goes down now. <?= e(business_name()) ?>'s revenue, cash and stock do not change."
      data-confirm-title="Record distributor sale" data-confirm-button="Save distributor sale" data-confirm-variant="primary">
    <?= csrf_field() ?>
    <input type="hidden" name="idempotency_key" value="<?= e((string) old('idempotency_key', $formKey)) ?>">

    <div class="card mb-4">
        <div class="card-header"><h2 class="section-title">Distributor and customer</h2></div>
        <div class="card-body">
            <div class="grid gap-x-4 md:grid-cols-2 xl:grid-cols-4">
                <div><?= View::component('form_select', ['name' => 'distributor_id', 'label' => 'Distributor', 'required' => true, 'placeholder' => 'Choose the distributor…',
                    'options' => $distNames, 'value' => $selectedDistributor, 'help' => 'Who made the sale. Only registered distributors hold stock.']) ?></div>
                <div><?= View::component('form_field', ['name' => 'seller_name', 'label' => 'Sold by', 'required' => true,
                    'help' => 'The distributor or its sales person. You are recorded separately as the encoder.', 'attrs' => ['maxlength' => 120]]) ?></div>
                <div><?= View::component('form_field', ['name' => 'customer_name', 'label' => 'Customer name', 'help' => 'Leave blank for a walk-in customer.', 'attrs' => ['maxlength' => 150]]) ?></div>
                <div><?= View::component('form_field', ['name' => 'customer_contact', 'label' => 'Customer contact', 'attrs' => ['maxlength' => 120]]) ?></div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="section-title">Products sold</h2></div>
        <?php if ($itemsError): ?><div class="alert alert-danger mx-5 mt-4"><?= e($itemsError) ?></div><?php endif; ?>
        <div class="table-wrap">
            <table class="table app-table po-lines">
                <caption class="sr-only">Products sold by the distributor</caption>
                <thead><tr>
                    <th class="col-product">Product (distributor's stock)</th><th class="text-right">Held</th><th class="text-right col-qty">Qty</th>
                    <th class="text-right col-money">Selling price (<?= e(currency_symbol()) ?>)</th><th class="text-right col-money">Discount (<?= e(currency_symbol()) ?>)</th>
                    <th class="text-right col-money">Line total</th><th class="col-remove"><span class="sr-only">Remove</span></th>
                </tr></thead>
                <tbody id="ds-lines-body">
                <?php foreach ($rows as $n => $row): ?>
                    <?= $line($oldKeys[$n] ?? $n, $row) ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <template id="ds-line-template"><?= $line('__I__', [], true) ?></template>
        <div class="card-body">
            <div class="flex flex-wrap justify-between gap-4">
                <button type="button" class="btn btn-secondary self-start" id="ds-add-line" hidden><?= icon('plus') ?>Add line</button>
                <dl class="po-totals mb-0">
                    <dt>Subtotal</dt><dd><output id="ds-subtotal">—</output></dd>
                    <dt><label for="field-discount">Sale discount (<?= e(currency_symbol()) ?>)</label></dt>
                    <dd><input type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" class="form-input text-right<?= field_error('discount') ? ' input-error' : '' ?>"
                               id="field-discount" name="discount" value="<?= e((string) old('discount', '')) ?>">
                        <?php if (field_error('discount')): ?><div class="form-error"><?= e(field_error('discount')) ?></div><?php endif; ?></dd>
                    <dt class="text-lg">Total</dt><dd class="text-lg font-bold"><output id="ds-total">—</output></dd>
                    <?php if ($showCost): ?><dt class="text-slate-500">Distributor's cost</dt><dd class="text-slate-500"><output id="ds-cost">—</output></dd>
                    <dt class="text-slate-500">Distributor's profit</dt><dd class="text-slate-500"><output id="ds-profit">—</output></dd><?php endif; ?>
                </dl>
            </div>
            <p class="mt-4 text-xs text-slate-500">The selling price starts at <?= e(business_name()) ?>'s suggested retail price; enter the price the distributor actually charged.
                The distributor's cost is what it paid <?= e(business_name()) ?> for these units. Every amount is recalculated when you save.</p>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header"><h2 class="section-title">Customer payment to the distributor</h2></div>
        <div class="card-body">
            <div class="grid gap-x-4 md:grid-cols-2 xl:grid-cols-4">
                <div><?= View::component('form_field', ['name' => 'amount_paid', 'label' => 'Amount collected (' . currency_symbol() . ')', 'type' => 'number',
                    'help' => 'Blank = paid in full. 0 = the customer still owes the distributor.', 'attrs' => ['min' => 0, 'step' => '0.01', 'inputmode' => 'decimal']]) ?></div>
                <div><?= View::component('form_select', ['name' => 'payment_method', 'label' => 'Method', 'options' => $methods, 'value' => (string) old('payment_method', 'cash')]) ?></div>
                <div><?= View::component('form_field', ['name' => 'reference_no', 'label' => 'Reference no.', 'help' => 'Required for GCash, bank transfer and cheque.', 'attrs' => ['maxlength' => 60]]) ?></div>
                <div><?= View::component('form_field', ['name' => 'remarks', 'label' => 'Remarks', 'attrs' => ['maxlength' => 500]]) ?></div>
            </div>
            <p class="mb-0 text-xs text-slate-500">This is money the distributor collects from its customer. It is never <?= e(business_name()) ?> cash and does not reduce what the distributor owes <?= e(business_name()) ?>.</p>
        </div>
    </div>

    <div class="flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary"<?= $stock === [] ? ' disabled' : '' ?>>Save distributor sale</button>
        <a class="btn btn-secondary" href="<?= e(route('distributor_sales.index')) ?>">Cancel</a>
    </div>
</form>
