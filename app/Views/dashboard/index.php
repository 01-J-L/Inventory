<?php
/**
 * @var array<string, mixed> $user
 * @var array<string, mixed> $d   only the widgets this role may see
 */
use App\Core\View;

$hour = (int) now_local()->format('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$firstName = explode(' ', trim((string) $user['full_name']))[0];
$link = static fn (?string $route): ?string => $route !== null && route_exists($route) ? route($route) : null;
$hasAnyWidget = isset($d['inventory']) || isset($d['purchases']);
$movementLabels = [
    'opening' => ['Opening', 'info'],
    'purchase' => ['Stock-in', 'success'],
    'purchase_reversal' => ['Reversal', 'danger'],
    'sale' => ['Sale', 'neutral'],
    'void_return' => ['Return', 'warning'],
    'adjustment_in' => ['Adjust +', 'success'],
    'adjustment_out' => ['Adjust −', 'danger'],
];
?>
<p class="mb-5 text-sm text-slate-500">
    <?= e($greeting) ?>, <strong class="text-slate-800"><?= e($firstName) ?></strong>. Today is <?= e($d['today_label']) ?>.
</p>

<?php if (isset($d['inventory'])): $i = $d['inventory']['stats']; ?>
<div class="grid grid-cols-2 gap-4 xl:grid-cols-4">
    <div><?= View::component('stat_card', [
        'label' => 'Products', 'value' => number_format($i['products']), 'icon' => 'box', 'tone' => 'primary',
        'hint' => number_format($i['active']) . ' active · ' . number_format($i['draft']) . ' draft',
        'href' => $link('products.index')]) ?></div>
    <div><?= View::component('stat_card', [
        'label' => 'Units in stock', 'value' => number_format($i['stock_qty']), 'icon' => 'layers', 'tone' => 'neutral',
        'hint' => 'Across all products', 'href' => $link('inventory.index')]) ?></div>
    <div><?= View::component('stat_card', [
        'label' => 'Low stock', 'value' => number_format($i['low_stock']), 'icon' => 'alert',
        'tone' => $i['low_stock'] > 0 ? 'warning' : 'neutral', 'hint' => 'At or below reorder level',
        'href' => $link('inventory.index')]) ?></div>
    <div><?= View::component('stat_card', [
        'label' => 'Out of stock', 'value' => number_format($i['out_of_stock']), 'icon' => 'alert',
        'tone' => $i['out_of_stock'] > 0 ? 'danger' : 'neutral', 'hint' => 'Active products with none left',
        'href' => $link('inventory.index')]) ?></div>
</div>
<?php endif; ?>

<div class="mt-6 grid gap-4 xl:grid-cols-3">
    <?php if (isset($d['inventory'])): ?>
    <div class="xl:col-span-2">
        <div class="card h-full">
            <div class="card-header">
                <h2 class="section-title">Low and out-of-stock items</h2>
                <?php if ($link('inventory.index') !== null): ?><a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e($link('inventory.index')) ?>">View inventory</a><?php endif; ?>
            </div>
            <?= View::component('data_table', [
                'caption' => 'Products at or below their reorder level',
                'empty' => 'No active product is at or below its reorder level.',
                'columns' => [
                    ['key' => 'sku', 'label' => 'SKU'],
                    ['key' => 'name', 'label' => 'Product'],
                    ['key' => 'stock_qty', 'label' => 'In stock', 'align' => 'end', 'render' => static fn ($r) =>
                        (int) $r['stock_qty'] === 0 ? '<span class="badge badge-danger">Out of stock</span>' : e(number_format((int) $r['stock_qty']) . ' ' . ($r['unit'] ?? ''))],
                    ['key' => 'reorder_level', 'label' => 'Reorder at', 'align' => 'end'],
                ],
                'rows' => $d['inventory']['low_items'],
            ]) ?>
        </div>
    </div>
    <?php endif; ?>

    <div>
        <div class="card h-full">
            <div class="card-header"><h2 class="section-title">Needs attention</h2></div>
            <?php if ($d['tasks'] === []): ?>
                <div class="card-body"><?= View::component('empty_state', ['icon' => 'check', 'title' => 'All clear', 'text' => 'Nothing needs your attention right now.']) ?></div>
            <?php else: ?>
                <ul class="task-list">
                    <?php foreach ($d['tasks'] as $t): $href = $link($t['route']); ?>
                        <li class="task-item task-<?= e($t['tone']) ?>">
                            <?= icon($t['tone'] === 'info' ? 'clock' : 'alert') ?>
                            <span><?= e($t['text']) ?><?php if ($href !== null): ?> <a class="font-semibold text-brand-700 hover:underline" href="<?= e($href) ?>">Open</a><?php endif; ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="mt-6 grid gap-4 xl:grid-cols-3">
    <?php if (isset($d['movements'])): ?>
    <div class="xl:col-span-2">
        <div class="card h-full">
            <div class="card-header">
                <h2 class="section-title">Recent stock movements</h2>
                <?php if ($link('inventory.movements') !== null): ?><a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e($link('inventory.movements')) ?>">View all</a><?php endif; ?>
            </div>
            <?= View::component('data_table', [
                'caption' => 'Most recent stock movements',
                'empty' => 'No stock movements recorded yet.',
                'columns' => [
                    ['key' => 'created_at', 'label' => 'When', 'render' => static fn ($r) => e(local_datetime($r['created_at'], 'M j, g:i A'))],
                    ['key' => 'name', 'label' => 'Product', 'render' => static fn ($r) => '<span class="strong">' . e($r['name']) . '</span><div class="muted">' . e($r['sku']) . '</div>'],
                    ['key' => 'movement_type', 'label' => 'Type', 'render' => static function ($r) use ($movementLabels) {
                        [$label, $tone] = $movementLabels[$r['movement_type']] ?? [$r['movement_type'], 'neutral'];
                        return '<span class="badge badge-' . e($tone) . '">' . e($label) . '</span>';
                    }],
                    ['key' => 'qty_change', 'label' => 'Qty', 'align' => 'end', 'render' => static fn ($r) =>
                        '<span class="font-semibold ' . ((int) $r['qty_change'] >= 0 ? 'text-emerald-700' : 'text-red-600') . '">' . ((int) $r['qty_change'] > 0 ? '+' : '') . e(number_format((int) $r['qty_change'])) . '</span>'],
                ],
                'rows' => $d['movements'],
            ]) ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if (isset($d['purchases'])): $p = $d['purchases']; ?>
    <div>
        <div class="card h-full">
            <div class="card-header">
                <h2 class="section-title">Recent stock-in</h2>
                <?php if ($link('purchases.index') !== null): ?><a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e($link('purchases.index')) ?>">View all</a><?php endif; ?>
            </div>
            <?php
            $cols = [
                ['key' => 'po_number', 'label' => 'Purchase', 'render' => static fn ($r) =>
                    (route_exists('purchases.show') ? '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('purchases.show', ['id' => $r['id']])) . '">' . e($r['po_number']) . '</a>' : e($r['po_number']))
                    . ($r['status'] === 'reversed' ? ' <span class="badge badge-neutral">Reversed</span>' : '')],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'units', 'label' => 'Units', 'align' => 'end', 'render' => static fn ($r) => e(number_format((int) $r['units']))],
            ];
            if ($p['show_money']) {
                $cols[] = ['key' => 'total', 'label' => 'Amount', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['total']))];
            }
            ?>
            <?= View::component('data_table', ['caption' => 'Most recent purchases', 'empty' => 'No stock-in recorded yet.', 'columns' => $cols, 'rows' => $p['recent']]) ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if (!$hasAnyWidget): ?>
    <div class="card"><div class="card-body">
        <?= View::component('empty_state', ['icon' => 'user', 'title' => 'Welcome',
            'text' => 'Your role has no dashboard figures. Use the menu to open the parts of the system you work with.']) ?>
    </div></div>
<?php endif; ?>
