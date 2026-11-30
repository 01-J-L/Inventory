<?php
/**
 * @var array<string, array<string, mixed>> $types
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var string $engine
 */
use App\Core\View;
use App\Services\ImportService;

$visibleTypes = array_intersect_key($types, array_flip(['products', 'suppliers', 'opening_stock']));
?>
<div class="mb-4 grid gap-4 md:grid-cols-2 xl:grid-cols-3">
    <?php foreach ($visibleTypes as $code => $t): ?>
    <div>
        <div class="card h-full"><div class="card-body flex flex-col">
            <h2 class="mb-1 text-base font-bold text-slate-900"><?= e($t['label']) ?></h2>
            <p class="mb-3 flex-1 text-xs text-slate-500"><?= e($t['help']) ?></p>
            <div class="flex flex-wrap items-center gap-2">
                <a class="btn btn-primary btn-sm" href="<?= e(route('imports.create') . '?type=' . $code) ?>"><?= icon('upload') ?>Import</a>
                <span class="text-xs text-slate-500">Template:</span>
                <a class="text-xs font-semibold text-brand-700 hover:underline" href="<?= e(route('imports.template', ['type' => $code, 'format' => 'xlsx'])) ?>">Excel</a>
                <a class="text-xs font-semibold text-brand-700 hover:underline" href="<?= e(route('imports.template', ['type' => $code, 'format' => 'csv'])) ?>">CSV</a>
            </div>
        </div></div>
    </div>
    <?php endforeach; ?>
</div>

<?= View::component('filters', ['route' => 'imports.index', 'query' => $query, 'fields' => [
    ['name' => 'type', 'label' => 'Kind', 'type' => 'select', 'options' => ['' => 'All'] + array_map(static fn ($t) => $t['label'], $visibleTypes)],
    ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'Any'] + ImportService::STATUSES],
]]) ?>
<div class="card overflow-hidden">
    <div class="card-header"><h2 class="section-title">Import history</h2></div>
    <?= View::component('data_table', [
        'caption' => 'Import history',
        'empty' => 'No imports yet.',
        'columns' => [
            ['key' => 'id', 'label' => '#', 'render' => static fn ($b) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('imports.show', ['id' => $b['id']])) . '">#' . (int) $b['id'] . '</a>'],
            ['key' => 'created_at', 'label' => 'Uploaded', 'class' => 'whitespace-nowrap', 'render' => static fn ($b) => e(local_datetime($b['created_at'], 'M j, Y g:i A')) . '<div class="mt-0.5 text-xs text-slate-500">' . e($b['created_by_name']) . '</div>'],
            ['key' => 'entity', 'label' => 'Kind', 'render' => static fn ($b) => e(ImportService::types()[$b['entity']]['label'] ?? $b['entity'])],
            ['key' => 'file_name', 'label' => 'File', 'render' => static fn ($b) => '<span class="break-all">' . e($b['file_name']) . '</span>'],
            ['key' => 'status', 'label' => 'Status', 'render' => static fn ($b) => import_status_badge($b['status'])],
            ['key' => 'counts', 'label' => 'Result', 'render' => static fn ($b) => $b['status'] === 'imported'
                ? e(sprintf('%d added · %d updated · %d skipped · %d errors', $b['inserted_rows'], $b['updated_rows'], $b['skipped_rows'], $b['error_rows'])) : '<span class="text-slate-500">—</span>'],
        ],
        'rows' => $pager['data'],
    ]) ?>
    <div class="border-t border-slate-100 px-5 py-3"><?= View::component('pagination', ['pager' => $pager, 'route' => 'imports.index', 'query' => $query]) ?></div>
</div>
<p class="mt-3 text-xs text-slate-500">Files are kept privately on the server and never run as code. Excel files are read with the <?= e($engine) ?>; formulas are not recalculated, the values saved in the file are used. Import history cannot be deleted.</p>
