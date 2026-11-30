<?php
/**
 * Search and filter bar (GET form, so results can be bookmarked and shared).
 *
 * @var string $route
 * @var array<string, int|string>|null $routeParams path parameters, e.g. ['id' => 5]
 * @var array<string, mixed> $query current values
 * @var list<array{name: string, label: string, type: string, options?: array<string, string>, placeholder?: string}> $fields
 *      type: search | select | date
 */
$routeParams = $routeParams ?? [];
$active = array_filter(array_intersect_key($query, array_flip(array_column($fields, 'name'))), static fn ($v) => $v !== null && $v !== '');
?>
<form method="get" action="<?= e(route($route, $routeParams)) ?>" class="app-filters mb-4" role="search">
    <div class="flex flex-wrap items-end gap-3">
        <?php foreach ($fields as $f): $id = 'f-' . $f['name']; $val = (string) ($query[$f['name']] ?? ''); ?>
            <div class="<?= $f['type'] === 'search' ? 'min-w-56 flex-1' : 'w-40' ?>">
                <label class="form-label" for="<?= e($id) ?>"><?= e($f['label']) ?></label>
                <?php if ($f['type'] === 'select'): ?>
                    <select class="form-select" id="<?= e($id) ?>" name="<?= e($f['name']) ?>">
                        <?php foreach ($f['options'] as $optValue => $optLabel): ?>
                            <option value="<?= e($optValue) ?>"<?= (string) $optValue === $val ? ' selected' : '' ?>><?= e($optLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php elseif ($f['type'] === 'date'): ?>
                    <input class="form-input" type="date" id="<?= e($id) ?>" name="<?= e($f['name']) ?>" value="<?= e($val) ?>">
                <?php else: ?>
                    <div class="relative">
                        <span class="pointer-events-none absolute inset-y-0 left-0 grid w-10 place-items-center text-slate-400"><?= icon('search') ?></span>
                        <input class="form-input pl-10" type="search" id="<?= e($id) ?>" name="<?= e($f['name']) ?>" value="<?= e($val) ?>"
                               placeholder="<?= e($f['placeholder'] ?? '') ?>" maxlength="100">
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <div class="flex items-center gap-2">
            <button type="submit" class="btn btn-primary">Apply</button>
            <?php if ($active !== []): ?>
                <a class="btn btn-secondary" href="<?= e(route($route, $routeParams)) ?>">Clear</a>
            <?php endif; ?>
        </div>
    </div>
</form>
