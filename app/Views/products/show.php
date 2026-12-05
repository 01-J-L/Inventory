<?php
/**
 * @var array<string, mixed> $product
 * @var list<array<string, mixed>> $movements
 * @var list<array<string, mixed>> $history
 */
use App\Core\View;
use App\Services\InventoryService;
use App\Services\ProductService;

$labels = ProductService::labels();
$margin = canSeeMargins() ? ProductService::margin($product['cost_price'], $product['selling_price']) : null;
$id = (int) $product['id'];
$describe = static function (array $h) use ($labels): string {
    $after = json_decode((string) $h['after_json'], true) ?: [];
    $before = json_decode((string) $h['before_json'], true) ?: [];
    switch ($h['action']) {
        case 'product.created':
            return 'Registered the product';
        case 'product.status_changed':
            return 'Status: ' . e($before['status'] ?? '?') . ' → <strong>' . e($after['status'] ?? '?') . '</strong>';
        case 'inventory.adjusted':
            return 'Stock adjusted ' . qty_change((int) ($after['qty'] ?? 0)) . ' → ' . e(number_format((int) ($after['stock_qty'] ?? 0)))
                . ' <span class="text-slate-500">(' . e($after['reason'] ?? '') . ')</span>';
        case 'product.updated':
            $parts = [];
            foreach ($after as $field => $new) {
                $old = $before[$field] ?? null;
                $parts[] = e($labels[$field] ?? $field) . ': ' . e($old === null || $old === '' ? '(empty)' : (string) $old)
                    . ' → <strong>' . e($new === null || $new === '' ? '(empty)' : (string) $new) . '</strong>';
            }
            return implode('<br>', $parts);
        default:
            return e($h['action']);
    }
};
?>
<div class="mb-4 flex flex-wrap items-center gap-2">
    <?= product_status_badge($product['status']) ?>
    <?php if ($product['status'] === 'active'): ?><?= stock_badge($product['stock_qty'], $product['reorder_level']) ?><?php endif; ?>
    <span class="text-xs text-slate-500">SKU <?= e($product['sku']) ?></span>
    <div class="ms-auto flex flex-wrap gap-2">
        <?php if (hasPermission('inventory.adjust') && $product['status'] !== 'inactive'): ?>
            <a class="btn btn-secondary" href="<?= e(route('inventory.adjust', ['product' => $id])) ?>"><?= icon('sliders') ?>Adjust stock</a>
        <?php endif; ?>
        <?php if (hasPermission('items.manage')): ?>
            <a class="btn btn-primary" href="<?= e(route('products.edit', ['id' => $id])) ?>"><?= icon('edit') ?>Edit</a>
            <?php if ($product['status'] === 'draft' && $product['unit'] && $product['cost_price'] !== null && $product['selling_price'] !== null): ?>
                <form method="post" action="<?= e(route('products.status', ['id' => $id])) ?>" class="m-0"
                      data-confirm="Make this product active? It will be available for sale." data-confirm-button="Make active" data-confirm-variant="primary">
                    <?= csrf_field() ?><input type="hidden" name="status" value="active">
                    <button type="submit" class="btn btn-primary">Make active</button>
                </form>
            <?php endif; ?>
            <?php if ($product['status'] !== 'inactive'): ?>
                <form method="post" action="<?= e(route('products.status', ['id' => $id])) ?>" class="m-0"
                      data-confirm="Deactivate this product? It will be hidden from lists and cannot be sold or adjusted. History is kept." data-confirm-button="Deactivate">
                    <?= csrf_field() ?><input type="hidden" name="status" value="inactive">
                    <button type="submit" class="btn btn-danger">Deactivate</button>
                </form>
            <?php else: ?>
                <form method="post" action="<?= e(route('products.status', ['id' => $id])) ?>" class="m-0">
                    <?= csrf_field() ?><input type="hidden" name="status" value="draft">
                    <button type="submit" class="btn btn-secondary">Reactivate as draft</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php if ($product['status'] === 'draft'): ?>
<div class="alert alert-warning mb-4">This product is a <strong>draft</strong>: it needs a unit, cost price and selling price before it can be made active and sold.</div>
<?php endif; ?>

<div class="grid gap-4 lg:grid-cols-2 2xl:grid-cols-3">
    <div class="card h-full">
        <div class="card-header"><h2 class="section-title">Details</h2></div>
        <div class="card-body">
            <dl class="details-list">
                <dt>Name</dt><dd><?= e($product['name']) ?></dd>
                <dt>SKU</dt><dd><?= e($product['sku']) ?></dd>
                <dt>Barcode</dt><dd><?= e($product['barcode'] ?? '—') ?></dd>
                <dt>Category</dt><dd><?= e($product['category_name'] ?? '—') ?></dd>
                <dt>Supplier</dt><dd><?php if ($product['supplier_id']): ?><a class="font-semibold text-brand-700 hover:underline" href="<?= e(route('suppliers.show', ['id' => $product['supplier_id']])) ?>"><?= e($product['supplier_name']) ?></a><?php else: ?>—<?php endif; ?></dd>
                <dt>Unit</dt><dd><?= e($product['unit'] ?? '—') ?></dd>
                <dt>Description</dt><dd><?= nl2br(e($product['description'] ?? '—')) ?></dd>
            </dl>
        </div>
    </div>
    <div class="card h-full">
        <div class="card-header"><h2 class="section-title">Price</h2></div>
        <div class="card-body">
            <dl class="details-list">
                <dt>Selling price</dt><dd class="font-semibold"><?= e(money_or_dash($product['selling_price'])) ?></dd>
                <dt>Cost price</dt><dd><?= e(money_or_dash($product['cost_price'])) ?></dd>
                <dt>Average cost</dt><dd><?= (float) $product['avg_cost'] > 0 ? e(peso($product['avg_cost'])) : '—' ?> <span class="text-xs text-slate-500">(from stock received)</span></dd>
                <?php if ($margin !== null): ?>
                    <dt>Profit per unit</dt><dd><?= e(peso($margin['profit'])) ?></dd>
                    <dt>Margin</dt><dd><?= e(number_format($margin['margin_pct'], 1)) ?>% of selling price</dd>
                    <dt>Markup</dt><dd><?= $margin['markup_pct'] === null ? '—' : e(number_format($margin['markup_pct'], 1)) . '% over cost' ?></dd>
                <?php endif; ?>
            </dl>
            <?php if ($margin !== null && $margin['profit'] < 0): ?><div class="alert alert-danger mt-3">The selling price is below the cost price.</div><?php endif; ?>
        </div>
    </div>
    <div class="card h-full lg:col-span-2 2xl:col-span-1">
        <div class="card-header"><h2 class="section-title">Stock</h2></div>
        <div class="card-body">
            <div class="text-4xl font-bold tracking-tight text-slate-900"><?= e(number_format((int) $product['stock_qty'])) ?> <span class="text-base font-normal text-slate-500"><?= e($product['unit'] ?? 'units') ?></span></div>
            <p class="mt-2 text-sm">Minimum level: <?= e(number_format((int) $product['reorder_level'])) ?></p>
            <?php if (canSeeValuation()): ?>
                <p class="mt-2 text-sm">Stock value at average cost: <strong><?= e(peso((int) $product['stock_qty'] * (float) $product['avg_cost'])) ?></strong></p>
            <?php endif; ?>
            <p class="mt-3 text-xs text-slate-500">Registered <?= e(local_datetime($product['created_at'], 'M j, Y')) ?><?= $product['created_by_name'] ? ' by ' . e($product['created_by_name']) : ' (workbook import)' ?>.
                <?php if ($product['updated_by_name']): ?>Last changed by <?= e($product['updated_by_name']) ?>.<?php endif; ?></p>
        </div>
    </div>
</div>

<div class="mt-4 grid gap-4 2xl:grid-cols-7">
    <div class="2xl:col-span-4">
        <div class="card h-full overflow-hidden">
            <div class="card-header">
                <h2 class="section-title">Recent stock movements</h2>
                <a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e(route('inventory.movements', ['product' => $id])) ?>">All movements</a>
            </div>
            <?= View::component('data_table', [
                'caption' => 'Recent stock movements',
                'empty' => 'No stock movements yet.',
                'columns' => [
                    ['key' => 'created_at', 'label' => 'When', 'class' => 'whitespace-nowrap', 'render' => static fn ($m) => e(local_datetime($m['created_at'], 'M j, Y g:i A'))],
                    ['key' => 'movement_type', 'label' => 'Type', 'render' => static fn ($m) => '<span class="badge badge-neutral">' . e(InventoryService::MOVEMENT_LABELS[$m['movement_type']] ?? $m['movement_type']) . '</span>'],
                    ['key' => 'qty_change', 'label' => 'Change', 'align' => 'end', 'render' => static fn ($m) => qty_change($m['qty_change'])],
                    ['key' => 'balance_after', 'label' => 'Balance', 'align' => 'end', 'render' => static fn ($m) => e(number_format((int) $m['balance_after']))],
                    ['key' => 'reason', 'label' => 'Reason / by', 'render' => static fn ($m) => e($m['reason'] ?? '') . '<div class="mt-0.5 text-xs text-slate-500">' . e($m['user_name']) . '</div>'],
                ],
                'rows' => $movements,
            ]) ?>
        </div>
    </div>
    <div class="2xl:col-span-3">
        <div class="card h-full">
            <div class="card-header"><h2 class="section-title">Change history</h2></div>
            <?php if ($history === []): ?>
                <div class="card-body text-sm text-slate-500">No changes recorded since the product was registered.</div>
            <?php else: ?>
            <ul class="divide-y divide-slate-100">
                <?php foreach ($history as $h): ?>
                    <li class="px-5 py-3">
                        <div class="text-xs text-slate-500"><?= e(local_datetime($h['created_at'], 'M j, Y g:i A')) ?> · <?= e($h['user_name'] ?? 'System') ?></div>
                        <div class="mt-1 text-sm"><?= $describe($h) ?></div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php /** @var list<array<string, mixed>> $prices */ $prices ??= []; ?>
<div class="card mt-4">
    <div class="card-header"><h2 class="section-title">Price and cost history</h2></div>
    <div class="card-body text-xs text-slate-500">Each price applies from its date until the next change. Past sales and stock-in keep the price and cost they were recorded with.</div>
    <?= View::component('data_table', [
        'caption' => 'Price and cost history',
        'empty' => 'No price history recorded yet.',
        'columns' => [
            ['key' => 'effective_from', 'label' => 'In force from', 'render' => static fn ($r) => e(local_datetime($r['effective_from']))],
            ['key' => 'cost_price', 'label' => 'Cost price', 'align' => 'end', 'render' => static fn ($r) => e(money_or_dash($r['cost_price']))],
            ['key' => 'selling_price', 'label' => 'Selling price', 'align' => 'end', 'render' => static fn ($r) => e(money_or_dash($r['selling_price']))],
            ['key' => 'reason', 'label' => 'Reason'],
            ['key' => 'user_name', 'label' => 'By', 'render' => static fn ($r) => e($r['user_name'] ?? 'System')],
        ],
        'rows' => $prices,
    ]) ?>
</div>
