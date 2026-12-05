<?php
/**
 * @var array<string, mixed> $order
 * @var list<array<string, mixed>> $items
 * @var list<array<string, mixed>> $payments
 * @var list<array<string, mixed>> $accounts
 * @var array<string, string> $methods
 * @var bool $justDone
 */
use App\Core\View;
use App\Support\Money;

$o = $order;
$id = (int) $o['id'];
$completed = $o['status'] === 'completed';
$profitVisible = canSeeMargins();
$balance = Money::toCents((string) $o['total']) - Money::toCents((string) $o['amount_paid']);
$profit = array_sum(array_map(static fn ($i) => Money::toCents((string) $i['line_profit']), $items)) - Money::toCents((string) $o['order_discount']);
$cost = array_sum(array_map(static fn ($i) => Money::toCents((string) $i['line_cost']), $items));
$lastCash = null;
foreach ($payments as $p) {
    if ($p['payment_method'] === 'cash' && $p['change_due'] !== null && $p['status'] === 'posted') {
        $lastCash = $p;
    }
}
?>
<?php if ($justDone && $completed): ?>
<div class="alert alert-success d-flex flex-wrap align-items-center gap-3">
    <div class="me-auto">
        <div class="fs-5 fw-semibold">Sale <?= e($o['order_number']) ?> completed · <?= e(peso($o['total'])) ?></div>
        <?php if ($lastCash !== null): ?><div>Cash received <?= e(peso($lastCash['amount_tendered'])) ?> · <strong class="fs-5">Change <?= e(peso($lastCash['change_due'])) ?></strong></div><?php endif; ?>
        <?php if ($balance > 0): ?><div><?= e(peso(Money::fromCents($balance))) ?> added to <?= e(sale_customer($o)) ?>'s balance.</div><?php endif; ?>
    </div>
    <a class="btn btn-primary" href="<?= e(route('sales.receipt', ['id' => $id])) ?>?print=1" target="_blank" rel="noopener"><?= icon('printer', 'icon me-1') ?>Print receipt</a>
    <a class="btn btn-success" href="<?= e(route('pos.index')) ?>"><?= icon('cart', 'icon me-1') ?>New sale</a>
</div>
<?php endif; ?>

<div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
    <?= sale_status_badge($o['status']) ?>
    <?php if ($completed): ?><?= payment_status_badge($o['payment_status']) ?><?php endif; ?>
    <span class="small text-body-secondary"><?= e(local_datetime($o['order_date'], 'M j, Y g:i A')) ?> · Cashier: <?= e($o['cashier']) ?></span>
    <div class="ms-auto d-flex gap-2">
        <a class="btn btn-outline-secondary" href="<?= e(route('sales.index')) ?>">Sales history</a>
        <a class="btn btn-primary" href="<?= e(route('sales.receipt', ['id' => $id])) ?>" target="_blank" rel="noopener"><?= icon('receipt', 'icon me-1') ?>Receipt</a>
    </div>
</div>

<?php if (!$completed): ?>
<div class="alert alert-danger">
    <strong>Voided</strong> on <?= e(local_datetime($o['voided_at'], 'M j, Y g:i A')) ?> by <?= e($o['voided_by_name'] ?? '') ?>. Reason: <?= e($o['void_reason']) ?>.
    The stock was returned and every payment reversed.
</div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-12 col-xl-8">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="section-title">Items</h2>
                <span class="small text-body-secondary">Customer: <strong><?= e(sale_customer($o)) ?></strong> (<?= $o['customer_type'] === 'distributor' ? 'distributor' : 'walk-in' ?>)</span>
            </div>
            <?php
            $cols = [
                ['key' => 'product_name', 'label' => 'Product', 'render' => static fn ($i) => '<a href="' . e(route('products.show', ['id' => $i['product_id']])) . '">' . e($i['product_name']) . '</a><div class="small text-body-secondary">' . e($i['sku'])
                    . (isset($i['current_product_name']) && $i['current_product_name'] !== $i['product_name'] ? ' · now named ' . e($i['current_product_name']) : '') . '</div>'],
                ['key' => 'qty', 'label' => 'Qty', 'align' => 'end', 'render' => static fn ($i) => e(number_format((int) $i['qty'])) . ' <span class="small text-body-secondary">' . e($i['unit'] ?? '') . '</span>'],
                ['key' => 'unit_price', 'label' => 'Price', 'align' => 'end', 'render' => static fn ($i) => e(peso($i['unit_price']))],
                ['key' => 'discount', 'label' => 'Discount', 'align' => 'end', 'render' => static fn ($i) => (float) $i['discount'] > 0 ? e(peso($i['discount'])) : '—'],
                ['key' => 'line_total', 'label' => 'Total', 'align' => 'end', 'render' => static fn ($i) => '<span class="fw-semibold">' . e(peso($i['line_total'])) . '</span>'],
            ];
            if ($profitVisible) {
                $cols[] = ['key' => 'line_cost', 'label' => 'Cost', 'align' => 'end', 'render' => static fn ($i) => e(peso($i['line_cost'])) . '<div class="small text-body-secondary">' . e(peso($i['unit_cost'])) . ' each</div>'];
                $cols[] = ['key' => 'line_profit', 'label' => 'Profit', 'align' => 'end', 'render' => static fn ($i) => '<span class="' . ((float) $i['line_profit'] < 0 ? 'text-danger' : '') . '">' . e(peso($i['line_profit'])) . '</span>'];
            }
            ?>
            <?= View::component('data_table', ['caption' => 'Items sold', 'empty' => 'No items.', 'columns' => $cols, 'rows' => $items]) ?>
            <div class="card-body">
                <dl class="po-totals ms-auto mb-0">
                    <dt>Subtotal</dt><dd><?= e(peso($o['subtotal'])) ?></dd>
                    <?php if ((float) $o['order_discount'] > 0): ?><dt>Order discount</dt><dd>− <?= e(peso($o['order_discount'])) ?></dd><?php endif; ?>
                    <dt class="fs-5">Total</dt><dd class="fs-5 fw-bold"><?= e(peso($o['total'])) ?></dd>
                    <?php if ($completed): ?>
                        <dt>Paid</dt><dd><?= e(peso($o['amount_paid'])) ?></dd>
                        <dt>Balance</dt><dd class="fw-semibold<?= $balance > 0 ? ' text-danger' : '' ?>"><?= e(peso(Money::fromCents($balance))) ?></dd>
                    <?php endif; ?>
                    <?php if ($profitVisible): ?>
                        <dt class="text-body-secondary">Cost of goods</dt><dd class="text-body-secondary"><?= e(peso(Money::fromCents($cost))) ?></dd>
                        <dt class="text-body-secondary">Gross profit</dt><dd class="text-body-secondary"><?= e(peso(Money::fromCents($profit))) ?></dd>
                    <?php endif; ?>
                </dl>
                <?php if ($o['remarks']): ?><p class="small mt-3 mb-0">Remarks: <?= e($o['remarks']) ?></p><?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-12 col-xl-4">
        <div class="card mb-3">
            <div class="card-header"><h2 class="section-title">Payments</h2></div>
            <?php if ($payments === []): ?>
                <div class="card-body text-body-secondary">No payment yet<?= $completed && $balance > 0 ? ': the full amount is on account.' : '.' ?></div>
            <?php else: ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($payments as $p): ?>
                <li class="list-group-item">
                    <div class="d-flex justify-content-between gap-2">
                        <span class="fw-semibold<?= $p['status'] === 'reversed' ? ' text-decoration-line-through text-body-secondary' : '' ?>"><?= e(peso($p['amount'])) ?> · <?= e(method_label($p['payment_method'])) ?></span>
                        <span class="small text-body-secondary text-nowrap"><?= e(local_datetime($p['payment_date'], 'M j, g:i A')) ?></span>
                    </div>
                    <div class="small text-body-secondary">
                        Into <?= e($p['account_name']) ?><?= $p['reference_no'] ? ' · Ref. ' . e($p['reference_no']) : '' ?>
                        <?php if ($p['amount_tendered'] !== null): ?> · received <?= e(peso($p['amount_tendered'])) ?>, change <?= e(peso($p['change_due'])) ?><?php endif; ?>
                        · by <?= e($p['created_by_name']) ?>
                    </div>
                    <?php if ($p['status'] === 'reversed'): ?>
                        <div class="small text-danger">Reversed by <?= e($p['reversed_by_name'] ?? '') ?>: <?= e($p['reversal_reason']) ?></div>
                    <?php elseif ($completed && $o['customer_type'] === 'distributor' && hasPermission('sales.void')): ?>
                        <form method="post" class="d-flex gap-2 mt-2" action="<?= e(route('sales.payments.reverse', ['id' => $id, 'payment' => $p['id']])) ?>"
                              data-confirm="Reverse this <?= e(peso($p['amount'])) ?> payment? It is taken back out of <?= e($p['account_name']) ?> and added back to the balance." data-confirm-button="Reverse payment">
                            <?= csrf_field() ?>
                            <label class="visually-hidden" for="rev-<?= (int) $p['id'] ?>">Reason</label>
                            <input class="form-control form-control-sm" id="rev-<?= (int) $p['id'] ?>" name="reversal_reason" placeholder="Reason" required minlength="5" maxlength="500">
                            <button class="btn btn-sm btn-outline-danger text-nowrap" type="submit">Reverse</button>
                        </form>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>

        <?php if ($completed && $balance > 0 && hasPermission('sales.create') && $accounts !== []): ?>
        <div class="card mb-3">
            <div class="card-header"><h2 class="section-title">Collect a payment</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e(route('sales.payments.store', ['id' => $id])) ?>" novalidate
                      data-confirm="Record this payment?" data-confirm-button="Record payment" data-confirm-variant="primary">
                    <?= csrf_field() ?>
                    <?= View::component('form_field', ['name' => 'amount_paid', 'label' => 'Amount (' . currency_symbol() . ')', 'type' => 'number', 'required' => true, 'value' => Money::fromCents($balance),
                        'help' => 'Balance: ' . peso(Money::fromCents($balance)), 'attrs' => ['min' => '0.01', 'step' => '0.01', 'inputmode' => 'decimal']]) ?>
                    <?= View::component('form_select', ['name' => 'payment_method', 'label' => 'Method', 'required' => true, 'options' => $methods, 'value' => 'cash']) ?>
                    <?= View::component('form_select', ['name' => 'financial_account_id', 'label' => 'Received into', 'required' => true, 'options' => array_column($accounts, 'name', 'id'), 'value' => (string) $accounts[0]['id']]) ?>
                    <?= View::component('form_field', ['name' => 'amount_tendered', 'label' => 'Cash received (' . currency_symbol() . ')', 'type' => 'number', 'help' => 'Cash only, to work out change. Optional.', 'attrs' => ['min' => 0, 'step' => '0.01']]) ?>
                    <?= View::component('form_field', ['name' => 'reference_no', 'label' => 'Reference no.', 'help' => 'Required for GCash, bank transfer and cheque.', 'attrs' => ['maxlength' => 60]]) ?>
                    <button type="submit" class="btn btn-primary">Record payment</button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($completed && hasPermission('sales.void')): ?>
        <div class="card border-danger-subtle">
            <div class="card-header"><h2 class="section-title">Void this sale</h2></div>
            <div class="card-body">
                <p class="small">Returns all items to stock and reverses every payment. The sale is kept, marked as voided. This cannot be undone.</p>
                <form method="post" action="<?= e(route('sales.void', ['id' => $id])) ?>" novalidate
                      data-confirm="Void <?= e($o['order_number']) ?> (<?= e(peso($o['total'])) ?>)? Stock comes back and payments are reversed." data-confirm-button="Void sale">
                    <?= csrf_field() ?>
                    <label class="form-label" for="field-void_reason">Reason</label>
                    <input class="form-control<?= field_error('void_reason') ? ' is-invalid' : '' ?>" id="field-void_reason" name="void_reason" required minlength="5" maxlength="500"
                           placeholder="e.g. customer returned the items" value="<?= e((string) old('void_reason', '')) ?>">
                    <?php if (field_error('void_reason')): ?><div class="invalid-feedback"><?= e(field_error('void_reason')) ?></div><?php endif; ?>
                    <button type="submit" class="btn btn-outline-danger mt-2">Void sale</button>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
