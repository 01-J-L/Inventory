<?php
/** @var array<string, array<string, mixed>> $types @var string $selected */
use App\Core\View;

$visibleTypes = array_intersect_key($types, array_flip(['products', 'suppliers', 'opening_stock']));
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Imports', 'fallbackRoute' => 'imports.index']) ?></div>
<div class="card form-medium">
    <div class="card-body">
        <form method="post" action="<?= e(route('imports.store')) ?>" enctype="multipart/form-data" novalidate>
            <?= csrf_field() ?>
            <fieldset class="mb-4">
                <legend class="form-label">What are you importing? <span class="text-red-600" aria-hidden="true">*</span></legend>
                <div class="space-y-2">
                <?php foreach ($visibleTypes as $code => $t): $current = (string) old('type', $selected); ?>
                    <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3 transition-colors hover:bg-slate-50" for="type-<?= e($code) ?>">
                        <input class="form-check mt-0.5" type="radio" name="type" id="type-<?= e($code) ?>" value="<?= e($code) ?>" <?= $current === $code ? 'checked' : '' ?>>
                        <span><span class="block text-sm font-semibold text-slate-900"><?= e($t['label']) ?></span>
                            <span class="block text-xs text-slate-500"><?= e($t['help']) ?></span></span>
                    </label>
                <?php endforeach; ?>
                </div>
            </fieldset>
            <div class="mb-4">
                <label class="form-label" for="field-file">Spreadsheet file <span class="text-red-600" aria-hidden="true">*</span></label>
                <input class="form-input<?= field_error('file') ? ' input-error' : '' ?>" type="file" id="field-file" name="file" accept=".xlsx,.csv" required aria-describedby="field-file-help">
                <?php if (field_error('file')): ?><div class="form-error"><?= e(field_error('file')) ?></div><?php endif; ?>
                <div class="form-help" id="field-file-help">Excel workbook (.xlsx) or CSV, up to 10 MB and <?= number_format(\App\Services\ImportService::MAX_ROWS) ?> rows. Your own workbook works: you choose the sheet and columns next. Nothing is saved until you confirm the preview.</div>
            </div>
            <div class="flex flex-wrap gap-2">
                <button class="btn btn-primary" type="submit">Upload and continue</button>
                <a class="btn btn-secondary" href="<?= e(route('imports.index')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
