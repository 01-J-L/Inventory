<?php
/**
 * One distributor downstream sale (0011).
 *
 * @var array<string, mixed> $sale
 * @var list<array<string, mixed>> $items
 * @var list<array<string, mixed>> $payments
 * @var array<string, string> $methods
 */
use App\Core\View;
use App\Support\Money;

$s = $sale;
$id = (int) $s['id'];
$completed = $s['status'] === 'completed';
$due = Money::toCents((string) $s['total']) - Money::toCents((string) $s['amount_paid']);
$showCost = canSeeMargins();
$canManage = hasPermission('distributor_sales.manage');
$canVoid = $canManage && hasPermission('sales.void');
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Distributor sales', 'fallbackRoute' => 'distributor_sales.index']) ?></div>

<div class="alert alert-info mb-4"><div>
    A sale by <strong><?= e($s['distributor_name']) ?></strong> to its own customer. Not <?= e(business_name()) ?> revenue: only the distributor's stock changed,
    and collections belong to the distributor.</div>
</div>

<div class="mb-4 flex flex-wrap items-center gap-2">
    <?php if ($completed): ?><?= payment_status_badge((string) $s['payment_status']) ?><?php else: ?><span class="badge badge-neutral">Voided</span><?php endif; ?>
    <span class="text-sm text-slate-500"><?= e(local_datetime($s['sale_date'], 'M j, Y g:i A')) ?> · Sold by <strong><?= e($s['seller_name']) ?></strong> · Encoded by <?= e($s['encoded_by_name']) ?></span>
    <div class="ml-auto flex gap-2">
        <a class="btn btn-secondary" href="<?= e(route('distributor_sales.index', [])) ?>?distributor=<?= (int) $s['distributor_id'] ?>">This distributor's sales</a>
        <a class="btn btn-primary" href="<?= e(route('distributor_sales.receipt', ['id' => $id])) ?>" target="_blank" rel="noopener"><?= icon('printer') ?>Sales record</a>
    </div>
</div>

<?php if (!$completed): ?>
    <div class="alert alert-danger mb-4"><div>
        <strong>Voided</strong> on <?= e(local_datetime($s['voided_at'], 'M j, Y g:i A')) ?> by <?= e($s['voided_by_name'] ?? '') ?>. Reason: <?= e($s['void_reason']) ?>.
        The units went back into the distributor's stock and every collection was reversed.
    </div></div>
<?php endif; ?>

<div class="grid gap-4 xl:grid-cols-3">
    <div class="xl:col-span-2">
        <div class="card h-full">
            <div class="card-header">
                <h2 class="section-title"><?= e($s['sale_number']) ?></h2>
                <span class="text-sm text-slate-500">Customer: <strong><?= e($s['customer_name'] ?? 'Walk-in customer') ?></strong><?= $s['customer_contact'] ? ' · ' . e($s['customer_contact']) : '' ?></span>
            </div>
            <?php
            $cols = [
                ['key' => 'name', 'label' => 'Product', 'render' => static fn ($i) => e($i['name']) . '<div class="muted">' . e($i['sku']) . '</div>'],
                ['key' => 'qty', 'label' => 'Qty', 'align' => 'end', 'render' => static fn ($i) => e(number_format((int) $i['qty'])) . ' <span class="muted">' . e($i['unit'] ?? '') . '</span>'],
                ['key' => 'unit_price', 'label' => 'Price', 'align' => 'end', 'render' => static fn ($i) => e(peso($i['unit_price']))],
                ['key' => 'discount', 'label' => 'Discount', 'align' => 'end', 'render' => static fn ($i) => Money::toCents((string) $i['discount']) > 0 ? e(peso($i['discount'])) : '—'],
                ['key' => 'line_total', 'label' => 'Total', 'align' => 'end', 'render' => static fn ($i) => '<strong>' . e(peso($i['line_total'])) . '</strong>'],
            ];
            if ($showCost) {
                $cols[] = ['key' => 'line_cost', 'label' => 'Distributor cost', 'align' => 'end', 'render' => static fn ($i) => e(peso($i['line_cost'])) . '<div class="muted">' . e(peso($i['unit_cost'])) . ' each</div>'];
                $cols[] = ['key' => 'line_profit', 'label' => 'Profit', 'align' => 'end', 'render' => static fn ($i) => '<span class="' . (Money::toCents((string) $i['line_profit']) < 0 ? 'text-red-600' : '') . '">' . e(peso($i['line_profit'])) . '</span>'];
            }
            ?>
            <?= View::component('data_table', ['caption' => 'Products sold', 'empty' => 'No items.', 'columns' => $cols, 'rows' => $items]) ?>
            <div class="card-body">
                <dl class="po-totals ml-auto mb-0">
                    <dt>Subtotal</dt><dd><?= e(peso($s['subtotal'])) ?></dd>
                    <?php if (Money::toCents((string) $s['discount']) > 0): ?><dt>Sale discount</dt><dd>− <?= e(peso($s['discount'])) ?></dd><?php endif; ?>
                    <dt class="text-lg">Total</dt><dd class="text-lg font-bold"><?= e(peso($s['total'])) ?></dd>
                    <?php if ($completed): ?>
                        <dt>Collected</dt><dd><?= e(peso($s['amount_paid'])) ?></dd>
                        <dt>Customer owes</dt><dd class="font-semibold<?= $due > 0 ? ' text-red-600' : '' ?>"><?= e(peso(Money::fromCents($due))) ?></dd>
                    <?php endif; ?>
                    <?php if ($showCost): ?>
                        <dt class="text-slate-500">Distributor's cost</dt><dd class="text-slate-500"><?= e(peso($s['cost_total'])) ?></dd>
                        <dt class="text-slate-500">Distributor's gross profit</dt><dd class="text-slate-500"><?= e(peso($s['gross_profit'])) ?></dd>
                    <?php endif; ?>
                </dl>
                <?php if ($s['remarks']): ?><p class="mt-3 mb-0 text-sm">Remarks: <?= e($s['remarks']) ?></p><?php endif; ?>
            </div>
        </div>
    </div>

    <div>
        <div class="card mb-4">
            <div class="card-header"><h2 class="section-title">Collections from the customer</h2></div>
            <?php if ($payments === []): ?>
                <div class="card-body text-slate-500">Nothing collected yet.</div>
            <?php else: ?>
                <ul class="divide-y divide-slate-100">
                <?php foreach ($payments as $p): ?>
                    <li class="px-5 py-3">
                        <div class="flex justify-between gap-2">
                            <span class="font-semibold<?= $p['status'] === 'reversed' ? ' line-through text-slate-400' : '' ?>"><?= e(peso($p['amount'])) ?> · <?= e($methods[$p['payment_method']] ?? $p['payment_method']) ?></span>
                            <span class="whitespace-nowrap text-sm text-slate-500"><?= e(local_datetime($p['payment_date'], 'M j, g:i A')) ?></span>
                        </div>
                        <div class="text-sm text-slate-500"><?= $p['reference_no'] ? 'Ref. ' . e($p['reference_no']) . ' · ' : '' ?>by <?= e($p['created_by_name']) ?></div>
                        <?php if ($p['status'] === 'reversed'): ?>
                            <div class="text-sm text-red-600">Reversed by <?= e($p['reversed_by_name'] ?? '') ?>: <?= e($p['reversal_reason']) ?></div>
                        <?php elseif ($completed && $canVoid): ?>
                            <form method="post" class="mt-2 flex gap-2" action="<?= e(route('distributor_sales.payments.reverse', ['id' => $id, 'payment' => $p['id']])) ?>"
                                  data-confirm="Reverse this <?= e(peso($p['amount'])) ?> collection? The customer will owe it to the distributor again." data-confirm-button="Reverse collection">
                                <?= csrf_field() ?>
                                <label class="sr-only" for="rev-<?= (int) $p['id'] ?>">Reason</label>
                                <input class="form-input" id="rev-<?= (int) $p['id'] ?>" name="reversal_reason" placeholder="Reason" required minlength="3" maxlength="500">
                                <button class="btn btn-danger btn-sm whitespace-nowrap" type="submit">Reverse</button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <?php if ($completed && $due > 0 && $canManage): ?>
        <div class="card mb-4">
            <div class="card-header"><h2 class="section-title">Record a collection</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e(route('distributor_sales.payments.store', ['id' => $id])) ?>" novalidate
                      data-confirm="Record this collection? It is the distributor's money, not <?= e(business_name()) ?> cash." data-confirm-button="Record collection" data-confirm-variant="primary">
                    <?= csrf_field() ?>
                    <?= View::component('form_field', ['name' => 'amount_paid', 'label' => 'Amount (' . currency_symbol() . ')', 'type' => 'number', 'required' => true,
                        'value' => Money::fromCents($due), 'help' => 'Still owed: ' . peso(Money::fromCents($due)), 'attrs' => ['min' => '0.01', 'step' => '0.01', 'inputmode' => 'decimal']]) ?>
                    <?= View::component('form_select', ['name' => 'payment_method', 'label' => 'Method', 'required' => true, 'options' => $methods, 'value' => 'cash']) ?>
                    <?= View::component('form_field', ['name' => 'reference_no', 'label' => 'Reference no.', 'help' => 'Required for GCash, bank transfer and cheque.', 'attrs' => ['maxlength' => 60]]) ?>
                    <?= View::component('form_field', ['name' => 'remarks', 'label' => 'Remarks', 'attrs' => ['maxlength' => 255]]) ?>
                    <button type="submit" class="btn btn-primary">Record collection</button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($completed && $canVoid): ?>
        <div class="card">
            <div class="card-header"><h2 class="section-title">Void this sale</h2></div>
            <div class="card-body">
                <p class="text-sm">The units go back into <?= e($s['distributor_name']) ?>'s stock at the cost they left at, and every collection is reversed. The record is kept, marked voided. This cannot be undone.</p>
                <form method="post" action="<?= e(route('distributor_sales.void', ['id' => $id])) ?>" novalidate
                      data-confirm="Void <?= e($s['sale_number']) ?> (<?= e(peso($s['total'])) ?>)? The distributor's stock comes back and collections are reversed." data-confirm-button="Void sale">
                    <?= csrf_field() ?>
                    <?= View::component('form_field', ['name' => 'void_reason', 'label' => 'Reason', 'required' => true, 'attrs' => ['minlength' => 3, 'maxlength' => 500, 'placeholder' => 'e.g. customer returned the items']]) ?>
                    <button type="submit" class="btn btn-danger">Void sale</button>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
