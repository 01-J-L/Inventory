<?php
/**
 * Printable receipt for thermal (58/80 mm) or regular printers. Standalone
 * page: no navigation, its own small stylesheet and script (CSP-safe).
 *
 * @var array<string, mixed> $order
 * @var list<array<string, mixed>> $items
 * @var list<array<string, mixed>> $payments
 * @var array<string, string> $company
 * @var array<string, mixed> $receipt
 * @var bool $autoPrint
 */
use App\Support\Money;

$o = $order;
$voided = $o['status'] === 'voided';
$posted = array_values(array_filter($payments, static fn ($p) => $p['status'] === 'posted' || $voided));
$balance = Money::toCents((string) $o['total']) - Money::toCents((string) $o['amount_paid']);
$title = $receipt['type'] === 'sales_invoice' ? 'SALES INVOICE' : 'ACKNOWLEDGEMENT RECEIPT';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title . ' ' . $o['order_number']) ?></title>
    <link rel="stylesheet" href="<?= e(asset('css/receipt.css')) ?>">
</head>
<body class="paper-<?= (int) $receipt['width'] ?>"<?= $autoPrint ? ' data-autoprint="1"' : '' ?>>
<div class="toolbar no-print">
    <button type="button" data-print>Print</button>
    <a href="<?= e(route('sales.show', ['id' => $o['id']])) ?>">Back to the sale</a>
</div>
<main class="receipt">
    <header class="center">
        <div class="biz"><?= e($company['name']) ?></div>
        <?php if ($company['address'] !== ''): ?><div><?= e($company['address']) ?></div><?php endif; ?>
        <?php if ($company['phone'] !== ''): ?><div>Tel. <?= e($company['phone']) ?></div><?php endif; ?>
        <?php if ($company['tin'] !== ''): ?><div>TIN <?= e($company['tin']) ?></div><?php endif; ?>
        <?php if ($receipt['header'] !== ''): ?><div><?= e($receipt['header']) ?></div><?php endif; ?>
        <div class="doc"><?= e($title) ?></div>
        <?php if ($receipt['type'] !== 'sales_invoice'): ?><div class="small">This is not an official receipt.</div><?php endif; ?>
        <?php if ($voided): ?><div class="voided">*** VOIDED ***</div><?php endif; ?>
    </header>

    <div class="rule"></div>
    <div class="row"><span>No.</span><span><?= e($o['order_number']) ?></span></div>
    <div class="row"><span>Date</span><span><?= e(local_datetime($o['order_date'], 'M j, Y g:i A')) ?></span></div>
    <div class="row"><span>Cashier</span><span><?= e($o['cashier']) ?></span></div>
    <div class="row"><span>Customer</span><span><?= e(sale_customer($o)) ?></span></div>
    <div class="rule"></div>

    <?php foreach ($items as $i): ?>
        <div class="item"><?= e($i['product_name']) ?></div>
        <div class="row"><span><?= e(number_format((int) $i['qty'])) ?> × <?= e(Money::fromCents(Money::toCents((string) $i['unit_price']))) ?></span><span><?= e(number_format((float) $i['qty'] * (float) $i['unit_price'], 2)) ?></span></div>
        <?php if ((float) $i['discount'] > 0): ?><div class="row small"><span>&nbsp;&nbsp;Discount</span><span>−<?= e(number_format((float) $i['discount'], 2)) ?></span></div><?php endif; ?>
    <?php endforeach; ?>
    <div class="rule"></div>
    <div class="row"><span>Subtotal</span><span><?= e(number_format((float) $o['subtotal'], 2)) ?></span></div>
    <?php if ((float) $o['order_discount'] > 0): ?><div class="row"><span>Discount</span><span>−<?= e(number_format((float) $o['order_discount'], 2)) ?></span></div><?php endif; ?>
    <div class="row total"><span>TOTAL</span><span><?= e(peso($o['total'])) ?></span></div>
    <div class="rule"></div>
    <?php foreach ($posted as $p): ?>
        <div class="row"><span><?= e(method_label($p['payment_method'])) ?><?= $p['status'] === 'reversed' ? ' (reversed)' : '' ?></span><span><?= e(number_format((float) $p['amount'], 2)) ?></span></div>
        <?php if ($p['amount_tendered'] !== null): ?>
            <div class="row small"><span>&nbsp;&nbsp;Cash received</span><span><?= e(number_format((float) $p['amount_tendered'], 2)) ?></span></div>
            <div class="row small"><span>&nbsp;&nbsp;Change</span><span><?= e(number_format((float) $p['change_due'], 2)) ?></span></div>
        <?php endif; ?>
        <?php if ($p['reference_no']): ?><div class="row small"><span>&nbsp;&nbsp;Ref.</span><span><?= e($p['reference_no']) ?></span></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$voided && $balance > 0): ?>
        <div class="row total"><span>BALANCE DUE</span><span><?= e(peso(Money::fromCents($balance))) ?></span></div>
    <?php endif; ?>
    <div class="rule"></div>
    <?php if ($receipt['footer'] !== ''): ?><div class="center"><?= e($receipt['footer']) ?></div><?php endif; ?>
    <div class="center small">Printed <?= e(now_local()->format('M j, Y g:i A')) ?></div>
</main>
<script src="<?= e(asset('js/receipt.js')) ?>"></script>
</body>
</html>
