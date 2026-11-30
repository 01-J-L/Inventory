<?php
/**
 * @var array<string, mixed> $batch
 * @var array<string, mixed> $type
 * @var array<string, mixed> $results
 * @var string $result
 */
use App\Core\View;

$id = (int) $batch['id'];
$link = static function (array $r) use ($batch): string {
    if (!$r['entity_id']) {
        return '';
    }
    $route = match ($batch['entity']) {
        'products', 'opening_stock' => hasPermission('items.view') ? 'products.show' : null,
        'suppliers' => hasPermission('items.view') ? 'suppliers.show' : null,
        default => null,
    };
    return $route ? ' <a class="text-xs font-semibold text-brand-700 hover:underline" href="' . e(route($route, ['id' => $r['entity_id']])) . '">Open</a>' : '';
};
?>
<div class="mb-4 flex flex-wrap items-center gap-2">
    <a class="btn btn-secondary" href="<?= e(route('imports.index')) ?>">Import history</a>
    <?= import_status_badge($batch['status']) ?>
</div>
<div class="mb-4 grid gap-4 xl:grid-cols-5">
    <div class="xl:col-span-2">
        <div class="card h-full"><div class="card-body">
            <dl class="details-list">
                <dt>Kind</dt><dd><?= e($type['label']) ?></dd>
                <dt>File</dt><dd class="break-all"><?= e($batch['file_name']) ?></dd>
                <?php if (!empty($batch['settings']['sheet'])): ?><dt>Sheet</dt><dd><?= e($batch['settings']['sheet']) ?>, header row <?= (int) $batch['settings']['header_row'] ?></dd><?php endif; ?>
                <dt>Uploaded</dt><dd><?= e(local_datetime($batch['created_at'], 'M j, Y g:i A')) ?> by <?= e($batch['created_by_name']) ?></dd>
                <?php if ($batch['completed_at']): ?><dt><?= $batch['status'] === 'cancelled' ? 'Cancelled' : 'Confirmed' ?></dt><dd><?= e(local_datetime($batch['completed_at'], 'M j, Y g:i A')) ?> by <?= e($batch['completed_by_name'] ?? '—') ?></dd><?php endif; ?>
                <dt>File fingerprint</dt><dd class="break-all"><code class="text-xs"><?= e(substr($batch['file_hash'], 0, 16)) ?>…</code></dd>
            </dl>
        </div></div>
    </div>
    <div class="xl:col-span-3">
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <?php foreach (['inserted' => ['Added', 'inserted_rows'], 'updated' => ['Updated', 'updated_rows'], 'skipped' => ['Skipped', 'skipped_rows'], 'error' => ['Errors', 'error_rows']] as $k => [$label, $col]): ?>
            <a class="card h-full no-underline <?= $result === $k ? 'border-brand-700' : '' ?>" href="<?= e(route('imports.show', ['id' => $id]) . ($result === $k ? '' : '?result=' . $k)) ?>">
                <div class="card-body"><div class="text-xs text-slate-500"><?= e($label) ?></div><div class="mt-1 text-2xl font-bold text-slate-900"><?= number_format((int) $batch[$col]) ?></div></div></a>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php if ($batch['status'] === 'imported'): ?>
<div class="card overflow-hidden">
    <div class="card-header"><h2 class="section-title">Row by row</h2></div>
    <?= View::component('data_table', [
        'caption' => 'Import results',
        'empty' => 'No rows.',
        'columns' => [
            ['key' => 'row_no', 'label' => 'Row'],
            ['key' => 'result', 'label' => 'Result', 'render' => static fn ($r) => import_row_badge($r['result'])],
            ['key' => 'raw_json', 'label' => 'Values', 'render' => static function ($r): string {
                $vals = array_filter((array) json_decode((string) $r['raw_json'], true), static fn ($v) => $v !== null && $v !== '');
                return '<span class="text-xs">' . e(implode(' · ', array_map(static fn ($v) => is_bool($v) ? ($v ? 'TRUE' : 'FALSE') : (string) $v, $vals))) . '</span>';
            }],
            ['key' => 'message', 'label' => 'Notes', 'render' => static fn ($r) => '<span class="text-xs">' . e((string) $r['message']) . '</span>' . $link($r)],
        ],
        'rows' => $results['data'],
    ]) ?>
    <div class="border-t border-slate-100 px-5 py-3"><?= View::component('pagination', ['pager' => $results, 'route' => 'imports.show', 'query' => array_filter(['id' => $id, 'result' => $result])]) ?></div>
</div>
<?php endif; ?>
