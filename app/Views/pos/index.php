<?php
/**
 * Point of sale (redesigned December 2026).
 *
 * Layout: products on the left (search, category chips, compact cards),
 * the order on the right (customer, cart, totals, payment, Complete sale).
 * Below 1024px the order panel follows the products and a sticky bar shows
 * the item count and total, jumping to the order.
 *
 * The form contract with SaleService::checkout() is unchanged: the server
 * recalculates every price, discount, total and stock level itself and
 * refuses the sale if anything changed. Totals shown here are a preview.
 *
 * @var string $formKey
 * @var list<array<string, mixed>> $products
 * @var list<array<string, mixed>> $distributors
 * @var list<array<string, mixed>> $accounts
 * @var array<string, string> $methods
 * @var string $businessCode
 */
use App\Core\Session;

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
$businessCode ??= 'MAIN';
$categories = [];
foreach ($products as $p) {
    if (($p['category'] ?? null) !== null && $p['category'] !== '') {
        $categories[(string) $p['category']] = true;
    }
}
ksort($categories, SORT_NATURAL | SORT_FLAG_CASE);
$data = [
    'products' => array_map(static fn ($p) => [
        'id' => (int) $p['id'], 'sku' => $p['sku'], 'barcode' => $p['barcode'], 'name' => $p['name'], 'unit' => $p['unit'],
        'price' => (string) $p['selling_price'], 'stock' => (int) $p['stock_qty'], 'category' => $p['category'],
        'reorder' => (int) ($p['reorder_level'] ?? 0),
    ], $products),
    'distributors' => array_map(static fn ($d): array => [
        'id' => (int) $d['id'], 'name' => (string) $d['name'], 'direct' => (string) $d['distributor_type'] === 'direct',
        'credit' => (int) $d['credit_allowed'] === 1, 'balanceLabel' => (float) $d['balance'] > 0 ? peso($d['balance']) : '',
    ], $distributors),
    'oldItems' => is_array($oldItems) ? array_values(array_filter($oldItems, 'is_array')) : [],
    'rejected' => $submittedKey !== '' || $messages !== [],
    'userId' => $userId,
    'business' => $businessCode,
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
<noscript><div class="alert alert-warning mb-4">The point of sale needs JavaScript. Please enable it in your browser.</div></noscript>
<script type="application/json" id="pos-data"><?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>

<?php if ($messages !== []): ?>
<div class="alert alert-danger mb-4" role="alert">
    <div><strong>The sale was not completed. Nothing was saved.</strong>
        <ul class="mt-2 list-disc pl-5"><?php foreach (array_unique($messages) as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul>
    </div>
</div>
<?php endif; ?>

<form method="post" action="<?= e(route('pos.checkout')) ?>" id="pos-form" class="pos" novalidate autocomplete="off"
      data-confirm="Complete this sale? Stock will be deducted and payment recorded now."
      data-confirm-title="Complete sale" data-confirm-button="Complete sale" data-confirm-variant="primary">
    <?= csrf_field() ?>
    <input type="hidden" name="idempotency_key" value="<?= e($formKey) ?>">

    <!-- ============================ Products ============================ -->
    <section class="pos-catalog card" aria-labelledby="pos-catalog-title">
        <div class="pos-catalog-head">
            <h2 class="sr-only" id="pos-catalog-title">Products</h2>
            <div class="pos-search">
                <span class="pos-search-icon" aria-hidden="true"><?= icon('search') ?></span>
                <input type="search" class="form-input" id="pos-search" placeholder="Search name or SKU, or scan a barcode" autofocus
                       aria-label="Search products by name, SKU or barcode" aria-describedby="pos-search-help">
            </div>
            <p class="sr-only" id="pos-search-help">Press Enter to add an exact SKU or barcode match. Scanners do this automatically.</p>
            <?php if ($categories !== []): ?>
            <div class="pos-chips" id="pos-categories" role="group" aria-label="Filter by category">
                <button type="button" class="pos-chip is-active" data-category="" aria-pressed="true">All</button>
                <?php foreach (array_keys($categories) as $c): ?>
                    <button type="button" class="pos-chip" data-category="<?= e($c) ?>" aria-pressed="false"><?= e($c) ?></button>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="pos-grid" id="pos-results" role="list" aria-live="polite"></div>
        <?php if ($products === []): ?>
            <div class="pos-empty">No products can be sold in <?= e($businessCode) ?> yet. A product must be <strong>active</strong>, priced and in stock (Products → Edit, then Stock-in).</div>
        <?php endif; ?>
    </section>

    <!-- ============================== Order ============================== -->
    <aside class="pos-order card" id="pos-order" aria-labelledby="pos-order-title">
        <div class="pos-order-head">
            <h2 class="section-title" id="pos-order-title">Current order <span class="pos-count" id="pos-count">0</span></h2>
            <button type="button" class="btn btn-ghost btn-sm" id="pos-clear">Clear</button>
        </div>

        <div class="pos-customer">
            <div class="pos-segment" role="radiogroup" aria-label="Customer type">
                <label><input type="radio" name="customer_type" id="ct-walk" value="walk_in"<?= $checkedCustomer('walk_in') ?>><span>Walk-in</span></label>
                <label><input type="radio" name="customer_type" id="ct-dist" value="distributor"<?= $checkedCustomer('distributor') ?><?= $distributors === [] ? ' disabled' : '' ?>><span>Distributor</span></label>
            </div>
            <div id="walk-in-fields"<?= $custType !== 'distributor' ? '' : ' hidden' ?>>
                <label class="sr-only" for="field-customer_name">Customer name (optional)</label>
                <input class="form-input" id="field-customer_name" name="customer_name" maxlength="150" placeholder="Customer name (optional)" value="<?= e((string) old('customer_name', '')) ?>">
            </div>
            <div id="distributor-fields"<?= $custType === 'distributor' ? '' : ' hidden' ?>>
                <label class="sr-only" for="pos-distributor-search">Search distributor</label>
                <input class="form-input" type="search" id="pos-distributor-search" placeholder="Search distributor" autocomplete="off">
                <p class="form-help" id="pos-distributor-selected">No distributor selected</p>
                <div class="pos-dist-list" id="pos-distributor-results" role="list" aria-live="polite"></div>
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

        <ul class="pos-cart" id="pos-cart-body" aria-label="Items in the order"></ul>
        <p class="pos-cart-empty" id="pos-cart-empty">No items yet. Tap a product to add it.</p>

        <div class="pos-totals">
            <div class="pos-row"><span>Subtotal</span><output id="pos-subtotal"><?= e($currency) ?>0.00</output></div>
            <div class="pos-row">
                <label for="field-order_discount">Order discount</label>
                <input type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" class="form-input pos-money-input" id="field-order_discount" name="order_discount" value="<?= e((string) old('order_discount', '')) ?>">
            </div>
            <div class="pos-grand"><span>Total</span><output id="pos-total"><?= e($currency) ?>0.00</output></div>
            <output id="pos-full" hidden></output>
        </div>

        <div id="amount-paid-row" class="pos-block" hidden>
            <label class="form-label" for="field-amount_paid">Amount paid now</label>
            <div class="flex gap-2">
                <input type="number" min="0" step="0.01" inputmode="decimal" class="form-input text-right" id="field-amount_paid" name="amount_paid" placeholder="Full amount" value="<?= e((string) old('amount_paid', '')) ?>">
                <button type="button" class="btn btn-secondary btn-sm" id="pos-pay-full">Full</button>
            </div>
            <p class="form-help" id="credit-help">Blank = paid in full. Enter less, or 0, to put the rest on the distributor's account.</p>
            <div class="pos-row mt-2"><span>Paid now</span><output id="pos-paid"><?= e($currency) ?>0.00</output></div>
            <div class="pos-row" id="pos-balance-row" hidden><span id="pos-balance-label">Balance on account</span><output id="pos-balance">—</output></div>
        </div>

        <div id="payment-details" class="pos-block">
            <span class="form-label">Payment method</span>
            <div class="pos-methods" role="radiogroup" aria-label="Payment method">
                <?php foreach ($methods as $code => $label): ?>
                    <label><input type="radio" name="payment_method" id="pm-<?= e($code) ?>" value="<?= e($code) ?>"<?= $checkedMethod($code) ?>><span><?= e($label) ?></span></label>
                <?php endforeach; ?>
            </div>
            <div id="tendered-row" class="mt-3">
                <label class="form-label" for="field-amount_tendered">Amount received</label>
                <input type="number" min="0" step="0.01" inputmode="decimal" class="form-input pos-tendered" id="field-amount_tendered" name="amount_tendered" placeholder="0.00" value="<?= e((string) old('amount_tendered', '')) ?>">
                <div class="pos-quick" id="pos-quick" aria-label="Quick amounts"></div>
                <div class="pos-change" id="pos-change-row"><span id="pos-change-label">Change</span><output id="pos-change">—</output></div>
            </div>
            <div id="reference-row" class="mt-3" hidden>
                <label class="form-label" for="field-reference_no">Reference no.</label>
                <input class="form-input" id="field-reference_no" name="reference_no" maxlength="60" value="<?= e((string) old('reference_no', '')) ?>">
            </div>
            <div class="mt-3">
                <label class="form-label" for="field-financial_account_id">Received into</label>
                <select class="form-select" id="field-financial_account_id" name="financial_account_id">
                    <?php foreach ($accounts as $a): ?>
                        <option value="<?= (int) $a['id'] ?>" data-type="<?= e($a['account_type']) ?>"<?= $selectedAccount($a['id']) ?>><?= e($a['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <details class="pos-block pos-more">
            <summary>Remarks</summary>
            <label class="sr-only" for="field-remarks">Remarks</label>
            <input class="form-input mt-2" id="field-remarks" name="remarks" maxlength="500" placeholder="Optional note on this sale" value="<?= e((string) old('remarks', '')) ?>">
        </details>

        <div class="pos-submit-wrap">
            <button type="submit" class="btn btn-primary btn-lg w-full" id="pos-submit" disabled>Complete sale</button>
            <p class="form-help text-center" id="pos-submit-help">Prices and stock are checked again on the server when you complete the sale.</p>
        </div>
    </aside>

    <!-- Small screens: always-visible order summary -->
    <a href="#pos-order" class="pos-mobile-bar" id="pos-mobile-bar">
        <span><span id="pos-mobile-count">0</span> item(s)</span>
        <strong id="pos-mobile-total"><?= e($currency) ?>0.00</strong>
        <span>View order ↓</span>
    </a>
</form>
