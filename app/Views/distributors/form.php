<?php
/**
 * @var array<string, mixed> $distributor
 */
use App\Core\View;

$editing = isset($distributor['id']);
$v = static fn (string $k): string => (string) ($distributor[$k] ?? '');
$credit = (string) old('credit_allowed', $editing || isset($distributor['credit_allowed']) ? (string) (int) ($distributor['credit_allowed'] ?? 0) : '1');
$status = (string) ($distributor['status'] ?? 'active');
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Distributors', 'fallbackRoute' => 'distributors.index']) ?></div>
<form method="post" action="<?= e($editing ? route('distributors.update', ['id' => $distributor['id']]) : route('distributors.store')) ?>" novalidate class="space-y-4">
    <?= csrf_field() ?>
    <?php if ($editing): ?><input type="hidden" name="_method" value="PUT"><?php endif; ?>
    <div class="card">
        <div class="card-header"><h2 class="section-title">Identity</h2></div>
        <div class="card-body grid gap-x-4 md:grid-cols-3">
            <div class="md:col-span-2"><?= View::component('form_field', ['name' => 'name', 'label' => 'Distributor name', 'value' => $v('name'), 'required' => true, 'attrs' => ['maxlength' => 150]]) ?></div>
            <div><?= View::component('form_select', ['name' => 'distributor_type', 'label' => 'Type', 'required' => true, 'value' => $v('distributor_type'),
                'options' => ['distributor' => 'Distributor', 'direct' => 'Direct (company channel)'], 'help' => 'NATURGANIC in the workbook is the direct channel.']) ?></div>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h2 class="section-title">Contact details</h2></div>
        <div class="card-body">
            <div class="grid gap-x-4 md:grid-cols-2">
                <div><?= View::component('form_field', ['name' => 'contact_person', 'label' => 'Contact person', 'value' => $v('contact_person'), 'attrs' => ['maxlength' => 120]]) ?></div>
                <div><?= View::component('form_field', ['name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'value' => $v('phone'), 'attrs' => ['maxlength' => 30, 'placeholder' => '09XX XXX XXXX']]) ?></div>
            </div>
            <?= View::component('form_field', ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'value' => $v('email'), 'attrs' => ['maxlength' => 190]]) ?>
            <?= View::component('form_field', ['name' => 'address', 'label' => 'Address', 'type' => 'textarea', 'value' => $v('address'), 'attrs' => ['rows' => 2, 'maxlength' => 255]]) ?>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h2 class="section-title">Credit and notes</h2></div>
        <div class="card-body grid gap-4 md:grid-cols-2">
            <div>
                <input type="hidden" name="credit_allowed" value="0">
                <div class="flex items-start gap-2">
                    <input class="form-check mt-1" type="checkbox" id="field-credit_allowed" name="credit_allowed" value="1"<?= $credit === '1' ? ' checked' : '' ?>>
                    <label class="text-sm font-medium text-slate-700" for="field-credit_allowed">May buy on credit (pay later or in parts)</label>
                </div>
                <div class="mt-4 rounded-xl border border-slate-200 p-3">
                    <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Status</div>
                    <div class="mt-1 flex flex-wrap items-center gap-2">
                        <span class="badge <?= e($status === 'active' ? 'badge-soft-success' : 'badge-soft-neutral') ?>"><?= e($status === 'active' ? 'Active' : 'Inactive') ?></span>
                        <span class="text-xs text-slate-500"><?= $editing ? 'Change status from the distributor page.' : 'New distributors start active.' ?></span>
                    </div>
                </div>
            </div>
            <?= View::component('form_field', ['name' => 'notes', 'label' => 'Notes', 'type' => 'textarea', 'value' => $v('notes'), 'attrs' => ['rows' => 3, 'maxlength' => 2000]]) ?>
        </div>
    </div>
    <div class="flex flex-wrap gap-2">
        <button type="submit" class="btn btn-primary"><?= $editing ? 'Save changes' : 'Register distributor' ?></button>
        <a class="btn btn-secondary" href="<?= e($editing ? route('distributors.show', ['id' => $distributor['id']]) : route('distributors.index')) ?>">Cancel</a>
    </div>
</form>
