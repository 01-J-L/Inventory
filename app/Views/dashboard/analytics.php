<?php
/**
 * Financial analytics on the dashboard (0011). Shown to roles with reports.view.
 *
 * @var array<string, mixed> $analytics from AnalyticsService::build()
 * @var array{distributors: list<array<string, mixed>>, products: list<array<string, mixed>>} $options
 */
use App\Core\View;

$f = $analytics['filters'];
$today = now_local()->format('Y-m-d');
$quick = [
    'This month' => [now_local()->format('Y-m-01'), $today],
    'Last 3 months' => [now_local()->modify('first day of -2 months')->format('Y-m-d'), $today],
    'This year' => [now_local()->format('Y-01-01'), $today],
    'Last 12 months' => [now_local()->modify('first day of -11 months')->format('Y-m-d'), $today],
];
$keep = array_filter(['distributor' => $f['distributor'], 'product' => $f['product']], static fn ($v) => $v !== null);
$distOpts = ['' => 'All distributors'] + array_column($options['distributors'], 'name', 'id');
$prodOpts = ['' => 'All products'] + array_column($options['products'], 'name', 'id');
$cards = [
    // key => [icon, tone]
    'total_sales' => ['receipt', 'primary'], 'direct_sales' => ['cart', 'neutral'], 'distributor_sales' => ['users', 'neutral'],
    'downstream_sales' => ['truck', 'neutral'], 'purchases' => ['box', 'neutral'], 'gross_profit' => ['chart', 'success'],
    'expenses' => ['wallet', 'warning'], 'net_profit' => ['chart', 'success'], 'inventory_value' => ['layers', 'neutral'],
    'receivables' => ['alert', 'warning'], 'collections' => ['bank', 'success'],
];
$groups = [
    'Sales over time' => ['daily', 'weekly', 'monthly', 'yearly'],
    'Channels and profit' => ['channels', 'profit_vs_expenses', 'net_profit', 'purchases_vs_sales', 'cash_flow', 'expenses_by_category'],
    'Products and stock' => ['top_products', 'slow_products', 'stock_overview', 'price_vs_cost', 'cost_trend'],
    'Distributors' => ['distributor_performance', 'downstream', 'balances'],
];
?>
<section class="mt-8" aria-labelledby="analytics-title">
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="section-title" id="analytics-title">Business analytics</h2>
            <p class="text-sm text-slate-500">
                <?= e(local_date($f['from'])) ?> to <?= e(local_date($f['to'])) ?>. Figures come from the same calculations as the reports; voided sales and reversed entries are excluded.
            </p>
        </div>
        <nav class="flex flex-wrap gap-2" aria-label="Quick date ranges">
            <?php foreach ($quick as $label => [$qf, $qt]): $on = $qf === $f['from'] && $qt === $f['to']; ?>
                <a class="btn btn-sm <?= $on ? 'btn-primary' : 'btn-secondary' ?>"<?= $on ? ' aria-current="true"' : '' ?>
                   href="<?= e(route('home') . '?' . http_build_query(['from' => $qf, 'to' => $qt] + $keep)) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>

    <?= View::component('filters', ['route' => 'home', 'query' => ['from' => $f['from'], 'to' => $f['to'], 'distributor' => (string) ($f['distributor'] ?? ''), 'product' => (string) ($f['product'] ?? '')], 'fields' => [
        ['name' => 'from', 'label' => 'From', 'type' => 'date'],
        ['name' => 'to', 'label' => 'To', 'type' => 'date'],
        ['name' => 'distributor', 'label' => 'Distributor', 'type' => 'select', 'options' => $distOpts],
        ['name' => 'product', 'label' => 'Product', 'type' => 'select', 'options' => $prodOpts],
    ]]) ?>

    <div class="grid grid-cols-1 gap-4 min-[400px]:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
        <?php foreach ($analytics['kpis'] as $key => [$label, $value, $hint]): [$ic, $tone] = $cards[$key] ?? ['chart', 'neutral'];
            if (in_array($key, ['net_profit', 'gross_profit'], true) && (float) $value < 0) { $tone = 'danger'; } ?>
            <div class="min-w-0"><?= View::component('stat_card', ['label' => $label, 'value' => peso($value), 'icon' => $ic, 'tone' => $tone, 'hint' => $hint]) ?></div>
        <?php endforeach; ?>
    </div>

    <?php foreach ($groups as $heading => $keys): ?>
        <h3 class="mt-8 mb-3 text-sm font-semibold uppercase tracking-wide text-slate-500"><?= e($heading) ?></h3>
        <div class="grid gap-4 lg:grid-cols-2">
            <?php foreach ($keys as $key): $c = $analytics['charts'][$key] ?? null; if ($c === null) { continue; }
                $id = 'chart-' . str_replace('_', '-', $key);
                $empty = $c['labels'] === [] || array_sum(array_map(static fn ($d) => array_sum(array_map('abs', array_map('floatval', array_filter($d['values'], static fn ($v) => $v !== null)))), $c['datasets'])) == 0;
                [$slug, $params] = $c['report'];
                $href = route_exists('reports.show') ? route('reports.show', ['report' => $slug]) . ($params !== [] ? '?' . http_build_query($params) : '') : null;
                $names = implode(', ', array_column($c['datasets'], 'label')); ?>
                <div class="card h-full min-w-0">
                    <div class="card-header">
                        <h4 class="section-title"><?= e($c['title']) ?></h4>
                        <?php if ($href !== null): ?><a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e($href) ?>">View report</a><?php endif; ?>
                    </div>
                    <div class="card-body">
                        <?php if ($empty): ?>
                            <?= View::component('empty_state', ['icon' => 'chart', 'title' => 'No data for these filters', 'text' => 'Try a wider date range or clear the filters.']) ?>
                        <?php else: ?>
                            <div class="chart-wrap"><canvas data-chart="<?= e($id) ?>" role="img"
                                aria-label="<?= e($c['title'] . ' chart: ' . $names . ', ' . count($c['labels']) . ' points. Open the report for the table.') ?>"></canvas></div>
                            <script type="application/json" id="<?= e($id) ?>"><?= json_encode(array_diff_key($c, ['report' => 1, 'title' => 1]),
                                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</section>
