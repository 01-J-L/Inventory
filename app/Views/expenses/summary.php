<?php
/**
 * @var array<string, mixed> $summary
 * @var string $from
 * @var string $to
 * @var array<string, string> $query
 */
use App\Core\View;
?>
<div class="card mb-3">
    <div class="card-body pb-0">
        <?= View::component('filters', ['route' => 'expenses.summary', 'query' => $query, 'fields' => [
            ['name' => 'from', 'label' => 'From', 'type' => 'date'],
            ['name' => 'to', 'label' => 'To', 'type' => 'date'],
        ]]) ?>
    </div>
</div>
<div class="row g-3">
    <div class="col-12 col-xl-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between">
                <h2 class="section-title">By category · <?= e(local_date($from)) ?> – <?= e(local_date($to)) ?></h2>
                <span class="fw-bold"><?= e(peso($summary['total'])) ?></span>
            </div>
            <?php if ($summary['by_category'] === []): ?>
                <div class="card-body text-body-secondary">No expenses in this period.</div>
            <?php else: ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($summary['by_category'] as $c): ?>
                <li class="list-group-item">
                    <div class="d-flex justify-content-between">
                        <a href="<?= e(route('expenses.index', ['category' => $c['id'], 'from' => $from, 'to' => $to, 'status' => 'posted'])) ?>"><?= e($c['name']) ?></a>
                        <span><strong><?= e(peso($c['total'])) ?></strong> <span class="small text-body-secondary">· <?= e(number_format((float) $c['share'], 1)) ?>% · <?= (int) $c['n'] ?> item<?= (int) $c['n'] === 1 ? '' : 's' ?></span></span>
                    </div>
                    <div class="share-bar mt-1" role="img" aria-label="<?= e(number_format((float) $c['share'], 1)) ?> percent of the total"><span class="share-w-<?= (int) round((float) $c['share']) ?>"></span></div>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-12 col-xl-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="section-title">Last 6 months</h2></div>
            <div class="card-body">
                <div class="chart-wrap"><canvas data-chart="expense-chart-data" role="img" aria-label="Bar chart of total expenses per month for the last 6 months"></canvas></div>
                <script type="application/json" id="expense-chart-data"><?= json_encode([
                    'type' => 'bar', 'label' => 'Expenses', 'money' => true,
                    'labels' => array_column($summary['by_month'], 'label'),
                    'values' => array_map(static fn ($m) => (float) $m['total'], $summary['by_month']),
                ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
                <table class="table table-sm mt-3 mb-0">
                    <caption class="visually-hidden">Expenses per month</caption>
                    <tbody>
                    <?php foreach ($summary['by_month'] as $m): ?>
                        <tr><td><?= e($m['label']) ?></td><td class="text-end"><?= e(peso($m['total'])) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<p class="small text-body-secondary mt-3 mb-0">Posted expenses only; reversed expenses are excluded.</p>
