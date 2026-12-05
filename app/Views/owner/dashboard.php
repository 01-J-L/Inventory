<?php
/**
 * Owner dashboard. Every peso figure comes from the report it links to.
 *
 * @var array<string, mixed> $user
 * @var array<string, mixed> $d
 */
use App\Core\View;
use App\Services\ReportService;
use App\Support\Money;

$m = $d['periods']['month'];
$reportLink = static fn (string $slug, array $q = []): string => route('reports.show', ['report' => $slug]) . ($q !== [] ? '?' . http_build_query($q) : '');
$monthQ = ['from' => $d['month_range'][0], 'to' => $d['month_range'][1]];
$tone = static fn (string $v): string => Money::toCents($v) < 0 ? 'danger' : 'success';

// Bar chart (SVG attributes only: the CSP forbids inline styles).
$trend = $d['trend'];
$max = 1;
foreach ($trend as $t) {
    $max = max($max, Money::toCents($t['net']));
}
$w = 720;
$h = 180;
$n = max(1, count($trend));
$slot = $w / $n;
$barW = max(2, $slot * 0.7);
?>
<?php $bizCode = \App\Core\Business::code(\App\Core\Auth::service()->database()); ?>
<p class="mb-5 text-sm text-slate-500">Business overview of <span class="business-badge"><?= e($bizCode) ?></span> for <strong class="text-slate-800"><?= e($user['full_name']) ?></strong>.
    Figures are the same as the linked reports and include <?= e($bizCode) ?> records only. Use the selector in the top bar to switch.</p>

<div class="grid grid-cols-2 gap-4 xl:grid-cols-5">
    <div><?= View::component('stat_card', ['label' => 'Net sales (month)', 'value' => peso($m['net_sales']), 'icon' => 'receipt', 'tone' => 'primary',
        'hint' => 'Today ' . peso($d['periods']['today']['net_sales']), 'href' => $reportLink('sales-daily', $monthQ)]) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Cost of goods sold', 'value' => peso($m['cogs']), 'icon' => 'box', 'tone' => 'neutral',
        'hint' => 'Cost frozen at each sale', 'href' => $reportLink('gross-profit', $monthQ)]) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Gross profit', 'value' => peso($m['gross_profit']), 'icon' => 'chart', 'tone' => $tone($m['gross_profit']),
        'hint' => 'Net sales − COGS', 'href' => $reportLink('gross-profit', $monthQ)]) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Operating expenses', 'value' => peso($m['expenses']), 'icon' => 'wallet', 'tone' => 'warning',
        'hint' => 'Posted this month', 'href' => $reportLink('expenses', $monthQ)]) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Net profit', 'value' => peso($m['net_profit']), 'icon' => 'chart', 'tone' => $tone($m['net_profit']),
        'hint' => 'Gross profit − expenses', 'href' => $reportLink('financial-summary', $monthQ)]) ?></div>
</div>

<div class="mt-6 grid gap-4 xl:grid-cols-3">
    <div class="xl:col-span-2">
        <div class="card h-full">
            <div class="card-header">
                <h2 class="section-title">Net sales, last 30 days</h2>
                <a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e($reportLink('sales-daily', ['from' => $trend[0]['date'] ?? '', 'to' => $d['month_range'][1]])) ?>">Daily sales report</a>
            </div>
            <div class="card-body">
                <svg viewBox="0 0 <?= $w ?> <?= $h + 20 ?>" class="w-full" role="img" aria-label="Net sales per day for the last 30 days">
                    <line x1="0" y1="<?= $h ?>" x2="<?= $w ?>" y2="<?= $h ?>" stroke="#cbd5e1" stroke-width="1"/>
                    <?php foreach ($trend as $i => $t):
                        $c = Money::toCents($t['net']);
                        $bh = $c > 0 ? max(1, (int) round($c / $max * ($h - 10))) : 0;
                        $x = $i * $slot + ($slot - $barW) / 2; ?>
                        <rect x="<?= round($x, 1) ?>" y="<?= $h - $bh ?>" width="<?= round($barW, 1) ?>" height="<?= $bh ?>" rx="2" fill="#15803d"><title><?= e($t['label'] . ': ' . peso($t['net']) . ' net, ' . peso($t['profit']) . ' profit') ?></title></rect>
                        <?php if ($i % 5 === 0): ?><text x="<?= round($i * $slot + $slot / 2, 1) ?>" y="<?= $h + 15 ?>" font-size="10" text-anchor="middle" fill="#64748b"><?= e($t['label']) ?></text><?php endif; ?>
                    <?php endforeach; ?>
                </svg>
                <p class="mt-2 text-xs text-slate-500">Highest day: <?= e(peso(Money::fromCents($max === 1 ? 0 : $max))) ?>. Hover a bar for the day's figures. Voided sales are excluded.</p>
            </div>
        </div>
    </div>
    <div>
        <div class="card h-full">
            <div class="card-header"><h2 class="section-title">Position today</h2></div>
            <div class="card-body">
                <dl class="grid gap-3 text-sm">
                    <div class="flex justify-between"><dt>Funds in all accounts</dt><dd class="font-semibold"><?= e(peso($d['position']['funds'])) ?></dd></div>
                    <div class="flex justify-between"><dt>Owed by distributors</dt><dd class="font-semibold"><?= e(peso($d['position']['receivable'])) ?></dd></div>
                    <div class="flex justify-between"><dt>Owed to suppliers</dt><dd class="font-semibold"><?= e(peso($d['position']['payable'])) ?></dd></div>
                    <div class="flex justify-between"><dt>Inventory at average cost</dt><dd class="font-semibold"><?= e(peso($d['position']['inventory'])) ?></dd></div>
                </dl>
                <p class="mt-3 text-xs text-slate-500">From the <a class="hover:underline" href="<?= e($reportLink('financial-summary')) ?>">financial summary</a>.</p>
            </div>
        </div>
    </div>
</div>

<div class="mt-6 grid gap-4 xl:grid-cols-2">
    <div class="card">
        <div class="card-header"><h2 class="section-title">Profit by period</h2></div>
        <?= View::component('data_table', [
            'caption' => 'Net sales, cost, profit and expenses by period',
            'columns' => [
                ['key' => 'label', 'label' => 'Period'],
                ['key' => 'net_sales', 'label' => 'Net sales', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['net_sales']))],
                ['key' => 'gross_profit', 'label' => 'Gross profit', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['gross_profit']))],
                ['key' => 'expenses', 'label' => 'Expenses', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['expenses']))],
                ['key' => 'net_profit', 'label' => 'Net profit', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['net_profit']))],
            ],
            'rows' => array_values($d['periods']),
        ]) ?>
    </div>
    <div class="card">
        <div class="card-header"><h2 class="section-title">Top products this month</h2></div>
        <?= View::component('data_table', [
            'caption' => 'Products with the highest gross profit this month',
            'empty' => 'No sales this month yet.',
            'columns' => [
                ['key' => 'item', 'label' => 'Product'],
                ['key' => 'units', 'label' => 'Units', 'align' => 'end'],
                ['key' => 'net', 'label' => 'Net sales', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['net']))],
                ['key' => 'profit', 'label' => 'Gross profit', 'align' => 'end', 'render' => static fn ($r) => e(peso($r['profit']))],
            ],
            'rows' => $d['top_products'],
        ]) ?>
    </div>
</div>

<div class="mt-6 card">
    <div class="card-header">
        <h2 class="section-title">Administrator activity (sensitive changes)</h2>
        <a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e(route('audit.index')) ?>">Full audit trail</a>
    </div>
    <?php if ($d['admin_counts'] !== []): ?>
        <div class="card-body text-xs text-slate-500">Last 7 days:
            <?php $parts = []; foreach ($d['admin_counts'] as $action => $n) { $parts[] = e($action) . ' × ' . (int) $n; } echo implode(' · ', $parts); ?>
        </div>
    <?php endif; ?>
    <?= View::component('data_table', [
        'caption' => 'Recent price, stock, void, user, permission and settings changes made by Admin accounts',
        'empty' => 'No sensitive changes by Administrators yet.',
        'columns' => [
            ['key' => 'created_at', 'label' => 'When', 'render' => static fn ($a) => e(local_datetime($a['created_at']))],
            ['key' => 'username', 'label' => 'Admin', 'render' => static fn ($a) => e((string) $a['username'])],
            ['key' => 'action', 'label' => 'Action', 'render' => static fn ($a) => '<a class="hover:underline" href="' . e(route('audit.show', ['id' => $a['id']])) . '">' . e($a['action']) . '</a>'],
            ['key' => 'changes', 'label' => 'Change', 'render' => static fn ($a) => '<span class="text-xs">' . e(ReportService::describeChange($a['before_json'], $a['after_json'], 160)) . '</span>'],
        ],
        'rows' => $d['admin_activity'],
    ]) ?>
</div>
