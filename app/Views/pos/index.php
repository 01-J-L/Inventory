<?php
use App\Core\Session;
use App\Core\View;

$errors = Session::getFlash('errors', []);
$errors = is_array($errors) ? $errors : [];
$messages = [];
foreach ($errors as $field => $list) {
    foreach ((array) $list as $m) {
        $messages[] = (string) $m;
    }
}
$oldItems = old('items', []);
$submittedKey = (string) old('idempotency_key', '');
$custType = (string) old('customer_type', 'walk_in');
if ($distributors === [] && $custType === 'distributor') {
    $custType = 'walk_in';
}
$method = (string) old('payment_method', array_key_first($methods) ?: 'cash');
$currency = currency_symbol();
$user = currentUser();
$userId = is_array($user) ? (int) ($user['id'] ?? 0) : 0;
$distributorData = array_map(static function ($d): array {
    return [
        'id' => (int) $d['id'],
        'name' => (string) $d['name'],
        'direct' => (string) $d['distributor_type'] === 'direct',
        'credit' => (int) $d['credit_allowed'] === 1,
        'balanceLabel' => (float) $d['balance'] > 0 ? peso($d['balance']) : '',
    ];
}, $distributors);
$data = [
    'products' => array_map(static fn ($p) => [
        'id' => (int) $p['id'], 'sku' => $p['sku'], 'barcode' => $p['barcode'], 'name' => $p['name'], 'unit' => $p['unit'],
        'price' => (string) $p['selling_price'], 'stock' => (int) $p['stock_qty'], 'category' => $p['category'],
    ], $products),
    'distributors' => $distributorData,
    'accounts' => array_map(static fn ($a) => ['id' => (int) $a['id'], 'name' => $a['name'], 'type' => $a['account_type']], $accounts),
    'oldItems' => is_array($oldItems) ? array_values(array_filter($oldItems, 'is_array')) : [],
    'rejected' => $submittedKey !== '' || $messages !== [],
    'userId' => $userId,
    'currencySymbol' => $currency,
    'oldCustomerType' => $custType,
    'oldCustomerName' => (string) old('customer_name', ''),
    'oldDistributorId' => (string) old('distributor_id', ''),
    'oldOrderDiscount' => (string) old('order_discount', ''),
    'oldAmountPaid' => (string) old('amount_paid', ''),
    'oldAmountTendered' => (string) old('amount_tendered', ''),
    'oldPaymentMethod' => $method,
    'oldReferenceNo' => (string) old('reference_no', ''),
    'oldFinancialAccountId' => (string) old('financial_account_id', ''),
    'oldRemarks' => (string) old('remarks', ''),
];
$selectedDistributor = (string) old('distributor_id', '');
$checkedCustomer = static fn (string $value): string => $custType === $value ? ' checked' : '';
$checkedMethod = static fn (string $value): string => $method === $value ? ' checked' : '';
$selectedAccount = static fn ($id): string => (string) old('financial_account_id', '') === (string) $id ? ' selected' : '';
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Sales', 'fallbackRoute' => 'sales.index']) ?></div>
<noscript><div class="alert alert-warning mb-4">The point of sale needs JavaScript. Please enable it in your browser.</div></noscript>
<script type="application/json" id="pos-data"><?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>

<?php if ($messages !== []): ?>
<div class="alert alert-danger mb-4" role="alert">
    <div><strong>The sale was not completed. Nothing was saved.</strong>
        <ul class="mt-2 list-disc pl-5"><?php foreach (array_unique($messages) as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul>
    </div>
</div>
<?php endif; ?>

<form method="post" action="<?= e(route('pos.checkout')) ?>" id="pos-form" novalidate autocomplete="off"
      data-confirm="Complete this sale? Stock will be deducted and payment recorded now."
      data-confirm-title="Complete sale" data-confirm-button="Complete sale" data-confirm-variant="primary">
    <?= csrf_field() ?>
    <input type="hidden" name="idempotency_key" value="<?= e($formKey) ?>">

    <section class="card mb-4">
        <div class="card-header"><h2 class="section-title">Customer</h2></div>
        <div class="card-body">
            <div class="flex flex-wrap gap-3" role="radiogroup" aria-label="Customer type">
                <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-700">
                    <input class="form-check" type="radio" name="customer_type" id="ct-walk" value="walk_in"<?= $checkedCustomer('walk_in') ?>>
                    <span>Walk-in</span>
                </label>
                <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-700">
                    <input class="form-check" type="radio" name="customer_type" id="ct-dist" value="distributor"<?= $checkedCustomer('distributor') ?><?= $distributors === [] ? ' disabled' : '' ?>>
                    <span>Distributor</span>
                </label>
            </div>
            <div id="walk-in-fields" class="mt-4"<?= $custType !== 'distributor' ? '' : ' hidden' ?>>
                <label class="form-label" for="field-customer_name">Customer name <span class="font-normal text-slate-500">(optional)</span></label>
                <input class="form-input" id="field-customer_name" name="customer_name" maxlength="150" value="<?= e((string) old('customer_name', '')) ?>">
            </div>
            <div id="distributor-fields" class="mt-4"<?= $custType === 'distributor' ? '' : ' hidden' ?>>
                <label class="form-label" for="pos-distributor-search">Distributor</label>
                <input class="form-input" type="search" id="pos-distributor-search" placeholder="Search by name" autocomplete="off">
                <p class="form-help" id="pos-distributor-selected">No distributor selected</p>
                <div class="mt-2 grid max-h-56 gap-1 overflow-y-auto rounded-xl border border-slate-200 p-2" id="pos-distributor-results" role="list" aria-live="polite"></div>
                <select id="field-distributor_id" name="distributor_id" class="hidden" aria-hidden="true" tabindex="-1">
                    <option value="">Choose…</option>
                    <?php foreach ($distributors as $d): ?>
                        <option value="<?= (int) $d['id'] ?>" data-credit="<?= (int) $d['credit_allowed'] ?>"<?= $selectedDistributor === (string) $d['id'] ? ' selected' : '' ?>>
                            <?= e($d['name']) ?><?= (string) $d['distributor_type'] === 'direct' ? ' (direct)' : '' ?><?= (float) $d['balance'] > 0 ? ' · owes ' . e(peso($d['balance'])) : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="form-error" id="pos-distributor-error" hidden>Please choose a distributor first.</p>
            </div>
        </div>
    </section>

    <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_24rem]">
        <section class="card min-w-0">
            <div class="card-header"><h2 class="section-title">Find a product</h2></div>
            <div class="card-body">
                <label class="form-label" for="pos-search">Name, SKU or barcode</label>
                <div class="flex items-stretch gap-2">
                    <span class="inline-flex items-center rounded-lg border border-slate-300 bg-slate-50 px-3 text-slate-500"><?= icon('search') ?></span>
                    <input type="search" class="form-input" id="pos-search" placeholder="Name, SKU or scan a barcode" autofocus aria-describedby="pos-search-help">
                </div>
                <p class="form-help" id="pos-search-help">Press Enter to add an exact SKU or barcode match (scanners do this automatically).</p>
                <div class="pos-results mt-4" id="pos-results" role="list" aria-live="polite"></div>
                <?php if ($products === []): ?>
                    <p class="mt-4 text-sm text-slate-500">No products can be sold yet. A product needs to be <strong>active</strong> with a selling price (Products → Edit), and in stock.</p>
                <?php endif; ?>
            </div>
        </section>

        <aside class="grid min-w-0 gap-4 self-start lg:sticky lg:top-4">
            <section class="card">
                <div class="card-header">
                    <h2 class="section-title">Cart</h2>
                    <button type="button" class="btn btn-secondary btn-sm" id="pos-clear">Clear cart</button>
                </div>
                <div class="table-wrap max-h-[45vh] overflow-y-auto">
                    <table class="table po-lines mb-0">
                        <caption class="sr-only">Items in the cart</caption>
                        <thead><tr><th>Item</th><th>Qty</th><th class="num">Disc. (<?= e($currency) ?>)</th><th class="num">Total</th><th class="num">Remove</th></tr></thead>
                        <tbody id="pos-cart-body"></tbody>
                    </table>
                </div>
                <p class="px-5 py-8 text-center text-sm text-slate-500" id="pos-cart-empty">Your cart is empty. Search for a product above to add it.</p>
            </section>

            <section class="card">
                <div class="card-header"><h2 class="section-title">Summary &amp; payment</h2></div>
                <div class="card-body">
                    <dl class="po-totals w-full min-w-0">
                        <dt>Subtotal</dt><dd><output id="pos-subtotal"><?= e($currency) ?>0.00</output></dd>
                        <dt><label for="field-order_discount">Order discount (<?= e($currency) ?>)</label></dt>
                        <dd><input type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" class="form-input text-right" id="field-order_discount" name="order_discount" value="<?= e((string) old('order_discount', '')) ?>"></dd>
                        <dt>Full amount</dt><dd><output id="pos-full"><?= e($currency) ?>0.00</output></dd>
                        <dt class="text-lg font-bold">Total</dt><dd class="text-lg font-bold"><output id="pos-total"><?= e($currency) ?>0.00</output></dd>
                        <dt>Amount paid now (<?= e($currency) ?>)</dt><dd><output id="pos-paid"><?= e($currency) ?>0.00</output></dd>
                        <dt id="pos-change-label">Change (cash)</dt><dd id="pos-change-row"><output id="pos-change">—</output></dd>
                        <dt id="pos-balance-label" hidden>Remaining balance (distributor credit)</dt><dd id="pos-balance-row" hidden><output id="pos-balance">—</output></dd>
                    </dl>

                    <div id="amount-paid-row" class="mt-5 border-t border-slate-100 pt-4" hidden>
                        <label class="form-label" for="field-amount_paid">Amount paid now (<?= e($currency) ?>)</label>
                        <div class="flex gap-2">
                            <input type="number" min="0" step="0.01" inputmode="decimal" class="form-input text-right" id="field-amount_paid" name="amount_paid" placeholder="Full amount" value="<?= e((string) old('amount_paid', '')) ?>">
                            <button type="button" class="btn btn-secondary btn-sm" id="pos-pay-full">Full amount</button>
                        </div>
                        <p class="form-help" id="credit-help">Blank = paid in full. Enter less, or 0, to put the rest on the distributor's account.</p>
                    </div>

                    <div id="payment-details" class="mt-4 border-t border-slate-100 pt-4">
                        <div role="radiogroup" aria-label="Payment method">
                            <span class="form-label">Payment method</span>
                            <div class="flex flex-wrap gap-2">
                                <?php foreach ($methods as $code => $label): ?>
                                    <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-700">
                                        <input class="form-check" type="radio" name="payment_method" id="pm-<?= e($code) ?>" value="<?= e($code) ?>"<?= $checkedMethod($code) ?>>
                                        <span><?= e($label) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="mt-4 grid gap-3 sm:grid-cols-2">
                            <div id="tendered-row">
                                <label class="form-label" for="field-amount_tendered">Cash received (<?= e($currency) ?>)</label>
                                <input type="number" min="0" step="0.01" inputmode="decimal" class="form-input text-right" id="field-amount_tendered" name="amount_tendered" value="<?= e((string) old('amount_tendered', '')) ?>">
                            </div>
                            <div id="reference-row" hidden>
                                <label class="form-label" for="field-reference_no">Reference no.</label>
                                <input class="form-input" id="field-reference_no" name="reference_no" maxlength="60" value="<?= e((string) old('reference_no', '')) ?>">
                            </div>
                            <div class="sm:col-span-2">
                                <label class="form-label" for="field-financial_account_id">Received into</label>
                                <select class="form-select" id="field-financial_account_id" name="financial_account_id">
                                    <?php foreach ($accounts as $a): ?>
                                        <option value="<?= (int) $a['id'] ?>" data-type="<?= e($a['account_type']) ?>"<?= $selectedAccount($a['id']) ?>><?= e($a['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 border-t border-slate-100 pt-4">
                        <label class="form-label" for="field-remarks">Remarks <span class="font-normal text-slate-500">(optional)</span></label>
                        <input class="form-input" id="field-remarks" name="remarks" maxlength="500" value="<?= e((string) old('remarks', '')) ?>">
                    </div>
                    <button type="submit" class="btn btn-primary btn-lg mt-5 w-full" id="pos-submit" disabled>Complete sale</button>
                    <p class="form-help mt-2">Prices and stock are checked again when you complete the sale. If anything changed, nothing is saved and the cart comes back with the reason.</p>
                </div>
            </section>
        </aside>
    </div>
</form>
