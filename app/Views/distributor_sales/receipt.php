<?php
/**
 * Printable record of a distributor downstream sale (0011). Standalone page
 * (no layout), same thermal/regular paper styles as Naturganic receipts.
 * It is the DISTRIBUTOR's sale: the heading names the distributor, and the
 * footer says it is not a Naturganic receipt.
 *
 * @var array<string, mixed> $sale
 * @var list<array<string, mixed>> $items
 * @var list<array<string, mixed>> $payments
 * @var string $company
 * @var int $width 58 or 80
 */
use App\Services\DistributorSaleService;
use App\Support\Money;

$s = $sale;
$voided = $s['status'] === 'voided';
$m = static fn (string|int $c): string => number_format(intdiv((int) $c, 100)) . '.' . str_pad((string) (abs((int) $c) % 100), 2, '0', STR_PAD_LEFT);
$due = Money::toCents((string) $s['total']) - Money::toCents((string) $s['amount_paid']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e('Sales record ' . $s['sale_number']) ?></title>
    <link rel="stylesheet" href="<?= e(asset('css/receipt.css')) ?>">
</head>
<body class="paper-<?= (int) $width ?>">
<div class="toolbar no-print">
    <button type="button" data-print>Print</button>
    <a href="<?= e(route('distributor_sales.show', ['id' => $s['id']])) ?>">Back to the sale</a>
</div>
<main class="receipt">
    <header class="center">
        <div class="biz"><?= e($s['distributor_name']) ?></div>
        <div class="small">Distributor of <?= e($company) ?> products</div>
        <?php if ($s['distributor_phone']): ?><div>Tel. <?= e($s['distributor_phone']) ?></div><?php endif; ?>
        <div class="doc">SALES RECORD</div>
        <div class="small">Not an official receipt and not a <?= e($company) ?> receipt.</div>
        <?php if ($voided): ?><div class="voided">*** VOIDED ***</div><?php endif; ?>
    </header>

    <div class="rule"></div>
    <div class="row"><span>No.</span><span><?= e($s['sale_number']) ?></span></div>
    <div class="row"><span>Date</span><span><?= e(local_datetime($s['sale_date'], 'M j, Y g:i A')) ?></span></div>
    <div class="row"><span>Sold by</span><span><?= e($s['seller_name']) ?></span></div>
    <div class="row"><span>Customer</span><span><?= e($s['customer_name'] ?? 'Walk-in customer') ?></span></div>
    <div class="rule"></div>

    <?php foreach ($items as $i): $price = Money::toCents((string) $i['unit_price']); ?>
        <div class="item"><?= e($i['name']) ?></div>
        <div class="row"><span><?= e(number_format((int) $i['qty'])) ?> × <?= e($m($price)) ?></span><span><?= e($m((int) $i['qty'] * $price)) ?></span></div>
        <?php if (Money::toCents((string) $i['discount']) > 0): ?><div class="row small"><span>&nbsp;&nbsp;Discount</span><span>−<?= e($m(Money::toCents((string) $i['discount']))) ?></span></div><?php endif; ?>
    <?php endforeach; ?>
    <div class="rule"></div>
    <div class="row"><span>Subtotal</span><span><?= e($m(Money::toCents((string) $s['subtotal']))) ?></span></div>
    <?php if (Money::toCents((string) $s['discount']) > 0): ?><div class="row"><span>Discount</span><span>−<?= e($m(Money::toCents((string) $s['discount']))) ?></span></div><?php endif; ?>
    <div class="row total"><span>TOTAL</span><span><?= e(peso($s['total'])) ?></span></div>
    <div class="rule"></div>
    <?php foreach ($payments as $p): if ($p['status'] !== 'posted' && !$voided) { continue; } ?>
        <div class="row"><span><?= e(DistributorSaleService::METHODS[$p['payment_method']] ?? $p['payment_method']) ?><?= $p['status'] === 'reversed' ? ' (reversed)' : '' ?></span><span><?= e($m(Money::toCents((string) $p['amount']))) ?></span></div>
        <?php if ($p['reference_no']): ?><div class="row small"><span>&nbsp;&nbsp;Ref.</span><span><?= e($p['reference_no']) ?></span></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$voided && $due > 0): ?>
        <div class="row total"><span>BALANCE DUE</span><span><?= e(peso(Money::fromCents($due))) ?></span></div>
    <?php endif; ?>
    <div class="rule"></div>
    <div class="center small">Encoded by <?= e($s['encoded_by_name']) ?> for <?= e($s['distributor_name']) ?></div>
    <div class="center small">Printed <?= e(now_local()->format('M j, Y g:i A')) ?></div>
</main>
<script src="<?= e(asset('js/receipt.js')) ?>"></script>
</body>
</html>
