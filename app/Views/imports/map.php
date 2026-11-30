<?php
/**
 * @var array<string, mixed> $batch
 * @var array<string, mixed> $type
 * @var array{sheets: list<string>, hidden: list<string>, sheet: string, header_row: int, columns: array<int, string>, mapping: array<string, int|null>, sample: array<int, array<int, mixed>>} $layout
 */
use App\Core\View;

$id = (int) $batch['id'];
$opts = $batch['settings']['options'] ?? [];
$sheetOptions = [];
foreach ($layout['sheets'] as $s) {
    $sheetOptions[$s] = $s . (in_array($s, $layout['hidden'], true) ? ' (hidden sheet)' : '');
}
$colOptions = ['' => '— not in this file —'] + $layout['columns'];
$steps = ['Upload' => 'done', 'Choose columns' => 'current', 'Check preview' => '', 'Confirm' => ''];
?>
<div class="mb-4 flex flex-wrap items-center gap-2">
    <?= View::component('back_button', ['label' => 'Back to Imports', 'fallbackRoute' => 'imports.index']) ?>
    <span class="badge badge-info"><?= e($type['label']) ?></span>
    <span class="break-all text-sm text-slate-500"><?= e($batch['file_name']) ?></span>
    <form method="post" class="m-0 ms-auto" action="<?= e(route('imports.cancel', ['id' => $id])) ?>" data-confirm="Cancel this import? Nothing will be imported." data-confirm-button="Cancel import">
        <?= csrf_field() ?><button class="btn btn-secondary" type="submit">Cancel import</button></form>
</div>
<ol class="mb-4 flex flex-wrap gap-2">
    <?php foreach ($steps as $label => $state): ?>
    <li class="rounded-full px-3 py-1 text-xs font-semibold <?= $state === 'current' ? 'bg-brand-700 text-white' : ($state === 'done' ? 'bg-brand-100 text-brand-800' : 'bg-slate-100 text-slate-500') ?>"><?= e($label) ?></li>
    <?php endforeach; ?>
</ol>

<div class="card mb-4">
    <div class="card-header"><h2 class="section-title">1. Where is the data?</h2></div>
    <div class="card-body">
        <form method="get" action="<?= e(route('imports.map', ['id' => $id])) ?>" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 lg:items-end">
            <?php if (count($layout['sheets']) > 1): ?>
            <div>
                <label class="form-label" for="sheet">Sheet</label>
                <select class="form-select" id="sheet" name="sheet">
                    <?php foreach ($sheetOptions as $val => $label): ?><option value="<?= e($val) ?>" <?= $val === $layout['sheet'] ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                </select>
            </div>
            <?php else: ?><input type="hidden" name="sheet" value="<?= e($layout['sheet']) ?>"><?php endif; ?>
            <div>
                <label class="form-label" for="header_row">Header row number</label>
                <input class="form-input" type="number" min="1" max="1000" id="header_row" name="header_row" value="<?= (int) $layout['header_row'] ?>">
            </div>
            <div><button class="btn btn-secondary" type="submit">Show columns</button></div>
            <div class="text-xs text-slate-500 lg:col-span-4">The header row is the row with the column titles. The import starts on the row below it. It was detected automatically; change it if it looks wrong.</div>
        </form>
        <?php if ($layout['sample'] !== []): ?>
        <div class="table-wrap mt-4">
            <table class="table app-table">
                <caption class="sr-only">First rows under the header</caption>
                <thead><tr><th>Row</th><?php foreach ($layout['columns'] as $label): ?><th><?= e($label) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($layout['sample'] as $n => $cells): ?>
                    <tr><td class="num"><?= (int) $n ?></td><?php foreach ($layout['columns'] as $c => $label): ?><td><div class="cell"><?= e(is_bool($cells[$c] ?? null) ? ($cells[$c] ? 'TRUE' : 'FALSE') : (string) ($cells[$c] ?? '')) ?></div></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <p class="mt-4 text-sm text-slate-500">There are no rows under row <?= (int) $layout['header_row'] ?> on this sheet.</p>
        <?php endif; ?>
    </div>
</div>

<form method="post" action="<?= e(route('imports.map.save', ['id' => $id])) ?>" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="sheet" value="<?= e($layout['sheet']) ?>">
    <input type="hidden" name="header_row" value="<?= (int) $layout['header_row'] ?>">
    <div class="card mb-4">
        <div class="card-header"><h2 class="section-title">2. Which column holds what?</h2></div>
        <div class="card-body">
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            <?php foreach ($type['fields'] as $field => [$label, $required]):
                $name = 'map[' . $field . ']';
                $err = field_error('map_' . $field);
                $oldMap = old('map', null);
                $current = is_array($oldMap) && array_key_exists($field, $oldMap) ? (string) $oldMap[$field] : (string) ($layout['mapping'][$field] ?? '');
            ?>
                <div>
                    <label class="form-label" for="map-<?= e($field) ?>"><?= e($label) ?><?= $required ? ' <span class="text-red-600" aria-hidden="true">*</span>' : '' ?></label>
                    <select class="form-select<?= $err ? ' input-error' : '' ?>" id="map-<?= e($field) ?>" name="<?= e($name) ?>">
                        <?php foreach ($colOptions as $val => $text): ?><option value="<?= e((string) $val) ?>" <?= (string) $val === $current ? 'selected' : '' ?>><?= e($text) ?></option><?php endforeach; ?>
                    </select>
                    <?php if ($err): ?><div class="form-error"><?= e($err) ?></div><?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="card mb-4">
        <div class="card-header"><h2 class="section-title">3. Options</h2></div>
        <div class="card-body">
            <?php if ($type['updates']): $dup = (string) old('duplicates', $opts['duplicates'] ?? 'skip'); ?>
            <fieldset class="mb-4">
                <legend class="form-label">When a row matches an existing record</legend>
                <div class="space-y-2">
                    <label class="flex items-center gap-2 text-sm" for="dup-skip"><input class="form-check" type="radio" name="duplicates" id="dup-skip" value="skip" <?= $dup !== 'update' ? 'checked' : '' ?>>Skip it (keep what is in the system)</label>
                    <label class="flex items-center gap-2 text-sm" for="dup-update"><input class="form-check" type="radio" name="duplicates" id="dup-update" value="update" <?= $dup === 'update' ? 'checked' : '' ?>>Update it with the values in the file (empty cells never erase anything)</label>
                </div>
            </fieldset>
            <?php else: ?>
                <p class="mb-4 text-sm text-slate-500">Rows that match something already recorded are skipped, never imported twice.</p>
            <?php endif; ?>
            <?php if ($batch['entity'] === 'products'): ?>
            <label class="mb-4 flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3" for="opt-activate">
                <input class="form-check mt-0.5" type="checkbox" name="activate" id="opt-activate" value="1" <?= old('activate', !empty($opts['activate']) ? '1' : '') ? 'checked' : '' ?>>
                <span class="text-sm">Make new products sellable when they have a unit, cost and selling price (otherwise they are saved as drafts)</span>
            </label>
            <?php endif; ?>
            <div class="flex flex-wrap items-center gap-2">
                <button class="btn btn-primary" type="submit">Check the rows</button>
                <span class="text-xs text-slate-500">Nothing is saved yet.</span>
            </div>
        </div>
    </div>
</form>
