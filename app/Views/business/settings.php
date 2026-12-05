<?php
/**
 * Business profile of the active business (Owner and Admin).
 *
 * @var array<string, mixed> $business
 * @var array<string, array<string, mixed>> $fields
 * @var array<string, array{value: string, updated_at: ?string, updated_by: ?string}> $stored
 */
use App\Core\View;
use App\Support\SettingsCatalog;
?>
<div class="alert alert-info mb-4"><div>
    These details belong to <strong><?= e($business['name']) ?></strong> only: they are printed on its receipts,
    reports and exports and used for its SKUs and document numbers. To edit another business, switch workspace in the top bar.
</div></div>
<div class="card form-medium">
    <div class="card-body">
        <form method="post" action="<?= e(route('business.settings.update')) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="_method" value="PUT">
            <div class="mb-4">
                <div class="form-label">Workspace</div>
                <div><span class="badge badge-info"><?= e($business['code']) ?></span>
                    <span class="text-sm text-slate-600">Document numbers start with <code><?= e(\App\Support\BusinessContext::numberPrefix() ?: '(none)') ?></code></span></div>
            </div>
            <?= View::component('form_field', ['name' => 'description', 'label' => 'Description', 'value' => (string) old('description', (string) ($business['description'] ?? '')),
                'attrs' => ['maxlength' => 255]]) ?>
            <div class="grid gap-x-6 sm:grid-cols-2">
            <?php foreach ($fields as $key => $def):
                $field = SettingsCatalog::field($key);
                $value = (string) old($field, $stored[$key]['value'] ?? '');
                $type = match ($def['kind']) { 'email' => 'email', 'int' => 'number', 'textarea' => 'textarea', default => 'text' };
                $attrs = ['maxlength' => (int) ($def['max'] ?? 200)];
                if ($type === 'number') {
                    $attrs = ['min' => $def['min'] ?? 0, 'max' => $def['max'] ?? 100000, 'step' => 1, 'inputmode' => 'numeric'];
                }
                if ($type === 'textarea') {
                    $attrs['rows'] = 2;
                }
            ?>
                <div class="<?= $type === 'textarea' ? 'sm:col-span-2' : '' ?>">
                    <?= View::component('form_field', ['name' => $field, 'label' => $def['label'], 'type' => $type, 'value' => $value,
                        'help' => $def['help'] ?? null, 'required' => !empty($def['required']), 'attrs' => $attrs]) ?>
                </div>
            <?php endforeach; ?>
            </div>
            <button class="btn btn-primary" type="submit">Save <?= e($business['name']) ?> profile</button>
        </form>
    </div>
</div>
