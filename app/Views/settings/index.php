<?php
/**
 * @var array<string, array<string, mixed>> $catalog
 * @var array<string, array{value: string, updated_at: ?string, updated_by: ?string}> $stored
 * @var bool $canManage
 */
use App\Core\View;
use App\Support\SettingsCatalog;

$byGroup = [];
foreach ($catalog as $key => $def) {
    $byGroup[$def['group']][$key] = $def;
}
$ro = $canManage ? [] : ['disabled' => 'disabled'];
$visibleGroups = ['company' => 'Company information', 'inventory' => 'Inventory', 'sales' => 'Purchases', 'security' => 'Security'];
$groupIntros = [
    'company' => 'Printed on reports and exports.',
    'inventory' => 'Defaults for products and stock.',
    'sales' => 'How stock-in records are numbered.',
    'security' => 'Sign-in limits, session length and passwords.',
];
$visibleInSales = ['sales.purchase_prefix', 'finance.allow_negative_balance'];
$groupIntros['sales'] = 'How stock-in records are numbered, and whether money accounts may go below zero.';
$bizCode = \App\Core\Business::code(\App\Core\Auth::service()->database());
?>
<div class="alert alert-info mb-4"><div>Company, inventory and purchase settings below belong to <strong><?= e($bizCode) ?></strong> only
    (switch business in the top bar to edit the other one). Security settings are shared by MAIN and KMB.</div></div>
<div class="mb-4 flex flex-wrap items-center gap-2">
    <?php if (!$canManage): ?><span class="badge badge-neutral">Read-only</span><span class="text-sm text-slate-500">Only the Administrator can change settings.</span><?php endif; ?>
    <nav class="ms-auto flex flex-wrap gap-2" aria-label="Settings sections">
        <?php foreach ($visibleGroups as $g => $label): ?>
            <a class="btn btn-secondary btn-sm" href="#group-<?= e($g) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
</div>

<?php foreach ($visibleGroups as $group => $groupLabel): ?>
<section class="card mb-4" id="group-<?= e($group) ?>" aria-labelledby="h-<?= e($group) ?>">
    <div class="card-header"><div><h2 class="section-title" id="h-<?= e($group) ?>"><?= e($groupLabel) ?></h2><div class="text-xs text-slate-500"><?= e($groupIntros[$group]) ?></div></div></div>
    <div class="card-body">
        <?php if ($canManage): ?>
        <form method="post" action="<?= e(route('settings.update', ['group' => $group])) ?>" novalidate>
            <?= csrf_field() ?><input type="hidden" name="_method" value="PUT">
        <?php else: ?>
        <div>
        <?php endif; ?>
            <?php if ($group === 'sales' && $canManage): ?>
                <?php foreach ($byGroup['sales'] ?? [] as $key => $def):
                    if (in_array($key, $visibleInSales, true) || $def['kind'] === 'fixed') { continue; }
                    $field = SettingsCatalog::field($key);
                    $value = (string) ($stored[$key]['value'] ?? '');
                    if ($def['kind'] === 'methods'):
                        $picked = old($field, null);
                        $picked = is_array($picked) ? $picked : (json_decode($value, true) ?: []);
                        foreach ($picked as $m): ?><input type="hidden" name="<?= e($field) ?>[]" value="<?= e($m) ?>"><?php endforeach;
                    else: ?>
                        <input type="hidden" name="<?= e($field) ?>" value="<?= e((string) old($field, $value)) ?>">
                    <?php endif;
                endforeach; ?>
            <?php endif; ?>
            <div class="grid gap-x-6 sm:grid-cols-2 lg:grid-cols-3">
            <?php foreach ($byGroup[$group] ?? [] as $key => $def):
                if ($group === 'sales' && !in_array($key, $visibleInSales, true)) { continue; }
                $field = SettingsCatalog::field($key);
                $value = $stored[$key]['value'] ?? '';
                $help = $def['help'] ?? null;
                $wide = in_array($def['kind'], ['textarea', 'methods'], true) || $key === 'company.timezone';
            ?>
                <div class="<?= $wide ? 'sm:col-span-2' : '' ?>">
                <?php switch ($def['kind']):
                    case 'fixed': ?>
                        <div class="mb-4">
                            <div class="form-label"><?= e($def['label']) ?></div>
                            <div><?= e($def['display'][$value] ?? $value) ?> <span class="badge badge-neutral">Fixed</span></div>
                            <div class="form-help"><?= e($def['reason']) ?></div>
                        </div>
                    <?php break;
                    case 'select': ?>
                        <?= View::component('form_select', ['name' => $field, 'label' => $def['label'], 'options' => $def['options'], 'value' => $value, 'help' => $help, 'required' => !empty($def['required']), 'disabled' => !$canManage]) ?>
                    <?php break;
                    case 'bool': $checked = (string) old($field, $value) === '1'; ?>
                        <div class="mb-4">
                            <input type="hidden" name="<?= e($field) ?>" value="0">
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3" for="f-<?= e($field) ?>">
                                <input class="form-check mt-0.5" type="checkbox" role="switch" id="f-<?= e($field) ?>" name="<?= e($field) ?>" value="1" <?= $checked ? 'checked' : '' ?> <?= $canManage ? '' : 'disabled' ?>>
                                <span class="text-sm font-semibold text-slate-900"><?= e($def['label']) ?></span>
                            </label>
                            <?php if ($help): ?><div class="form-help"><?= e($help) ?></div><?php endif; ?>
                        </div>
                    <?php break;
                    case 'methods':
                        $current = old($field, null);
                        $current = is_array($current) ? $current : (json_decode($value, true) ?: []);
                        $err = field_error($field); ?>
                        <fieldset class="mb-4">
                            <legend class="form-label"><?= e($def['label']) ?></legend>
                            <div class="flex flex-wrap gap-4">
                            <?php foreach ($def['options'] as $m => $mLabel): ?>
                                <label class="flex items-center gap-2 text-sm" for="f-<?= e($field . '-' . $m) ?>">
                                    <input class="form-check" type="checkbox" id="f-<?= e($field . '-' . $m) ?>" name="<?= e($field) ?>[]" value="<?= e($m) ?>" <?= in_array($m, $current, true) ? 'checked' : '' ?> <?= $canManage ? '' : 'disabled' ?>>
                                    <?= e($mLabel) ?>
                                </label>
                            <?php endforeach; ?>
                            </div>
                            <?php if ($err): ?><div class="form-error"><?= e($err) ?></div><?php endif; ?>
                            <?php if ($help): ?><div class="form-help"><?= e($help) ?></div><?php endif; ?>
                        </fieldset>
                    <?php break;
                    default:
                        $type = match ($def['kind']) { 'email' => 'email', 'int', 'decimal' => 'number', 'textarea' => 'textarea', default => 'text' };
                        $attrs = $ro + ['maxlength' => (int) ($def['max'] ?? 200)];
                        if ($type === 'number') {
                            $attrs = $ro + ['min' => $def['min'], 'max' => $def['max'], 'step' => $def['kind'] === 'int' ? 1 : '0.01', 'inputmode' => $def['kind'] === 'int' ? 'numeric' : 'decimal'];
                        }
                        if ($type === 'textarea') {
                            $attrs['rows'] = 2;
                        } ?>
                        <?= View::component('form_field', ['name' => $field, 'label' => $def['label'], 'type' => $type, 'value' => $value, 'help' => $help, 'required' => !empty($def['required']), 'attrs' => $attrs]) ?>
                <?php endswitch; ?>
                </div>
            <?php endforeach; ?>
            </div>
            <?php if ($canManage): ?>
                <button class="btn btn-primary" type="submit">Save <?= e(strtolower($groupLabel)) ?></button>
            <?php endif; ?>
            <?php
            $last = null;
            foreach (array_keys($byGroup[$group] ?? []) as $k) {
                if (!empty($stored[$k]['updated_at']) && $stored[$k]['updated_by'] && ($last === null || $stored[$k]['updated_at'] > $last['updated_at'])) {
                    $last = $stored[$k];
                }
            }
            if ($last !== null): ?>
                <span class="ms-2 text-xs text-slate-500">Last changed <?= e(local_datetime($last['updated_at'], 'M j, Y g:i A')) ?> by <?= e($last['updated_by']) ?></span>
            <?php endif; ?>
        <?= $canManage ? '</form>' : '</div>' ?>
    </div>
</section>
<?php endforeach; ?>
<p class="text-xs text-slate-500">Every change is recorded in the audit trail with its old and new value. Database passwords and secret keys are never shown here: they stay in the <code>.env</code> file on the server.</p>
