<?php
/**
 * @var array<string, mixed> $batch
 * @var array<string, mixed> $type
 * @var array{rows: list<array<string, mixed>>, counts: array<string, int>, ignored: int, truncated: bool} $analysis
 * @var list<array<string, mixed>> $rows
 * @var int $shown
 * @var string $show
 * @var list<array<string, mixed>> $sameFile
 */
use App\Core\View;

$id = (int) $batch['id'];
$c = $analysis['counts'];
$total = array_sum($c);
$willSave = $c['new'] + $c['update'];
$labels = ['new' => 'New', 'update' => 'Will update', 'duplicate' => 'Duplicates (skipped)', 'unchanged' => 'No change', 'error' => 'Errors (skipped)'];
$fields = $type['fields'];
$steps = ['Upload' => 'done', 'Choose columns' => 'done', 'Check preview' => 'current', 'Confirm' => ''];
?>
<div class="mb-4 flex flex-wrap items-center gap-2">
    <?= View::component('back_button', ['label' => 'Back to Columns', 'fallbackRoute' => 'imports.index']) ?>
    <span class="badge badge-info"><?= e($type['label']) ?></span>
    <span class="break-all text-sm text-slate-500"><?= e($batch['file_name']) ?> · sheet "<?= e($batch['settings']['sheet']) ?>", header row <?= (int) $batch['settings']['header_row'] ?></span>
    <a class="btn btn-secondary ms-auto" href="<?= e(route('imports.map', ['id' => $id])) ?>">Change columns</a>
</div>
<ol class="mb-4 flex flex-wrap gap-2">
    <?php foreach ($steps as $label => $state): ?>
    <li class="rounded-full px-3 py-1 text-xs font-semibold <?= $state === 'current' ? 'bg-brand-700 text-white' : ($state === 'done' ? 'bg-brand-100 text-brand-800' : 'bg-slate-100 text-slate-500') ?>"><?= e($label) ?></li>
    <?php endforeach; ?>
</ol>

<?php if ($sameFile !== []): ?>
<div class="alert alert-warning mb-4">This exact file was already imported as
    <?= implode(', ', array_map(static fn ($s) => '<a class="font-semibold underline" href="' . e(route('imports.show', ['id' => $s['id']])) . '">#' . (int) $s['id'] . '</a>', $sameFile)) ?>.
    Rows already in the system will show as duplicates and be skipped.</div>
<?php endif; ?>
<?php if ($analysis['truncated']): ?>
<div class="alert alert-warning mb-4">The file has more than <?= number_format(\App\Services\ImportService::MAX_ROWS) ?> rows; only the first <?= number_format(\App\Services\ImportService::MAX_ROWS) ?> are imported. Split the file for the rest.</div>
<?php endif; ?>

<div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-5">
    <?php foreach ($labels as $k => $label): ?>
    <a class="card h-full no-underline <?= $show === $k ? 'border-brand-700' : '' ?>" href="<?= e(route('imports.preview', ['id' => $id]) . ($show === $k ? '' : '?show=' . $k)) ?>">
        <div class="card-body"><div class="text-xs text-slate-500"><?= e($label) ?></div><div class="mt-1 text-2xl font-bold <?= $k === 'error' && $c[$k] > 0 ? 'text-red-600' : 'text-slate-900' ?>"><?= number_format($c[$k]) ?></div></div>
    </a>
    <?php endforeach; ?>
</div>

<div class="card mb-4 overflow-hidden">
    <div class="card-header flex items-center gap-2"><h2 class="section-title">Rows<?= $show !== '' ? ': ' . e(strtolower($labels[$show] ?? '')) : '' ?></h2>
        <span class="ms-auto text-xs text-slate-500"><?= $shown > count($rows) ? 'First ' . count($rows) . ' of ' . number_format($shown) : number_format($shown) . ' rows' ?><?= $analysis['ignored'] > 0 ? ' · ' . number_format($analysis['ignored']) . ' empty rows ignored' : '' ?></span></div>
    <div class="table-wrap">
        <table class="table app-table">
            <caption class="sr-only">Preview of the rows to import</caption>
            <thead><tr><th>Row</th><th>Result</th>
                <?php foreach ($fields as $f => [$label]): if (($batch['settings']['mapping'][$f] ?? null) === null) { continue; } ?><th><?= e($label) ?></th><?php endforeach; ?>
                <th>Notes</th></tr></thead>
            <tbody>
            <?php if ($rows === []): ?><tr><td colspan="<?= count($fields) + 3 ?>" class="py-8 text-center text-slate-500">No rows<?= $show !== '' ? ' of this kind' : ' with data under the header row' ?>.</td></tr><?php endif; ?>
            <?php foreach ($rows as $r): ?>
                <tr class="<?= $r['status'] === 'error' ? 'bg-red-50' : '' ?>">
                    <td data-label="Row"><div class="cell"><?= (int) $r['row_no'] ?></div></td>
                    <td data-label="Result"><div class="cell"><?= import_row_badge($r['status']) ?></div></td>
                    <?php foreach ($fields as $f => [$label]): if (($batch['settings']['mapping'][$f] ?? null) === null) { continue; } $val = $r['values'][$f] ?? null; ?>
                        <td data-label="<?= e($label) ?>"><div class="cell"><?= e(is_bool($val) ? ($val ? 'TRUE' : 'FALSE') : (string) ($val ?? '')) ?></div></td>
                    <?php endforeach; ?>
                    <td data-label="Notes"><div class="cell text-xs"><?= e(implode(' ', $r['messages'])) ?></div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <?php if ($willSave === 0): ?>
            <p class="mb-3 text-sm">Nothing would be saved: <?= $total === 0 ? 'no rows were found under the header row.' : 'every row is a duplicate, unchanged or has an error.' ?></p>
            <div class="flex flex-wrap gap-2">
            <form method="post" action="<?= e(route('imports.cancel', ['id' => $id])) ?>"><?= csrf_field() ?><button class="btn btn-secondary" type="submit">Cancel this import</button></form>
            <?php if ($total > 0): ?>
            <form method="post" action="<?= e(route('imports.confirm', ['id' => $id])) ?>"><?= csrf_field() ?><input type="hidden" name="confirmed" value="1">
                <button class="btn btn-secondary" type="submit">Record the result in the import history</button></form>
            <?php endif; ?>
            </div>
        <?php else: ?>
        <form method="post" action="<?= e(route('imports.confirm', ['id' => $id])) ?>">
            <?= csrf_field() ?>
            <label class="mb-4 flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3" for="confirmed">
                <input class="form-check mt-0.5" type="checkbox" name="confirmed" id="confirmed" value="1" required>
                <span class="text-sm">I checked the preview. Import <strong><?= number_format($c['new']) ?></strong> new and update <strong><?= number_format($c['update']) ?></strong> existing <?= e(strtolower($type['label'])) ?>.
                    <?= $c['error'] + $c['duplicate'] + $c['unchanged'] > 0 ? number_format($c['error'] + $c['duplicate'] + $c['unchanged']) . ' other rows are skipped.' : '' ?></span>
            </label>
            <div class="flex flex-wrap gap-2">
                <button class="btn btn-primary" type="submit">Confirm import</button>
                <a class="btn btn-secondary" href="<?= e(route('imports.map', ['id' => $id])) ?>">Back to columns</a>
            </div>
            <p class="mt-2 text-xs text-slate-500">Everything is saved together in one step, or nothing is. Each record goes into the audit trail.</p>
        </form>
        <?php endif; ?>
    </div>
</div>
