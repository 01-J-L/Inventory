<?php
/**
 * Any report from ReportService, with filters, print and export.
 *
 * @var array<string, mixed> $report
 * @var array<string, string> $filters
 * @var list<array<string, mixed>> $fields
 * @var bool $canExport
 * @var bool $xlsx
 */
use App\Core\View;

$slug = $report['slug'];
$exportUrl = static fn (string $format): string => route('reports.export', ['report' => $slug]) . '?' . http_build_query($filters + ['format' => $format]);
?>
<div class="no-print mb-4 flex flex-wrap items-center gap-2">
    <a class="btn btn-secondary" href="<?= e(route('reports.index')) ?>">All reports</a>
    <span class="text-sm text-slate-500"><?= e($report['subtitle']) ?></span>
    <div class="ms-auto flex flex-wrap gap-2">
        <button type="button" class="btn btn-secondary" data-print><?= icon('printer') ?>Print</button>
        <?php if ($canExport): ?>
            <a class="btn btn-secondary" href="<?= e($exportUrl('csv')) ?>">Export CSV</a>
            <?php if ($xlsx): ?>
                <a class="btn btn-primary" href="<?= e($exportUrl('xlsx')) ?>">Export Excel</a>
            <?php else: ?>
                <span class="btn btn-primary pointer-events-none opacity-50" aria-disabled="true" title="Enable the PHP zip extension">Export Excel</span>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<?php if ($canExport && !$xlsx): ?>
<div class="no-print alert alert-info mb-4">Excel export needs the PHP <code>zip</code> extension (enable <code>extension=zip</code> in php.ini) or PhpSpreadsheet (<code>composer install</code>). CSV export works now and opens in Excel.</div>
<?php endif; ?>

<div class="print-only mb-4">
    <div class="text-lg font-bold"><?= e((string) \App\Services\SettingsService::get('company.name', config('app.name'))) ?></div>
    <h1 class="text-xl font-bold"><?= e($report['title']) ?></h1>
    <div class="text-sm"><?= e($report['subtitle']) ?></div>
    <div class="text-xs text-slate-500">Printed <?= e(now_local()->format('M j, Y g:i A')) ?> by <?= e(currentUser()['full_name'] ?? '') ?></div>
</div>

<div class="no-print">
    <?= View::component('filters', ['route' => 'reports.show', 'routeParams' => ['report' => $slug], 'query' => $filters, 'fields' => $fields]) ?>
</div>

<?php if ($report['cards'] !== []): ?>
<div class="mb-4 grid grid-cols-2 gap-4 xl:grid-cols-4">
    <?php foreach ($report['cards'] as [$label, $value, $type]): ?>
    <div class="card"><div class="card-body">
        <div class="text-xs font-semibold uppercase tracking-wide text-slate-500"><?= e($label) ?></div>
        <div class="mt-1 whitespace-nowrap text-xl font-bold text-slate-900"><?= report_cell($value, $type) ?></div>
    </div></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card overflow-hidden">
    <div class="table-wrap">
        <table class="table app-table report-table">
            <caption class="sr-only"><?= e($report['title'] . ', ' . $report['subtitle']) ?></caption>
            <thead><tr>
                <?php foreach ($report['columns'] as [$key, $label, $type]): ?>
                    <th class="<?= in_array($type, ['money', 'int', 'pct'], true) ? 'text-right' : '' ?>"><?= e($label) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php if ($report['rows'] === []): ?>
                <tr><td colspan="<?= count($report['columns']) ?>" class="py-8 text-center text-slate-500">Nothing to show for these filters.</td></tr>
            <?php endif; ?>
            <?php foreach ($report['rows'] as $row): ?>
                <tr class="<?= !empty($row['_strong']) ? 'bg-slate-50 font-semibold' : '' ?>">
                <?php foreach ($report['columns'] as [$key, $label, $type]): ?>
                    <td data-label="<?= e($label) ?>" class="<?= in_array($type, ['money', 'int', 'pct'], true) ? 'num' : '' ?>"><div class="cell"><?= report_cell($row[$key] ?? null, $type) ?></div></td>
                <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <?php if (!empty($report['totals'])): ?>
            <tfoot><tr>
                <?php foreach ($report['columns'] as [$key, $label, $type]): ?>
                    <td data-label="<?= e($label) ?>" class="<?= in_array($type, ['money', 'int', 'pct'], true) ? 'num' : '' ?>"><div class="cell"><?= report_cell($report['totals'][$key] ?? null, $type) ?></div></td>
                <?php endforeach; ?>
            </tr></tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>
<?php if ($report['notes'] !== []): ?>
<ul class="mt-3 list-inside list-disc text-xs text-slate-500">
    <?php foreach ($report['notes'] as $note): ?><li><?= e($note) ?></li><?php endforeach; ?>
</ul>
<?php endif; ?>
