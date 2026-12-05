<?php
/** @var array<string, mixed> $user @var array<string, string> $roles @var bool|null $isSelf */
use App\Core\View;

$editing = isset($user['id']);
$isSelf = $isSelf ?? false;
$v = static fn (string $k): string => (string) ($user[$k] ?? '');
$roleHelp = [
    'warehouse' => 'Products, stock-in and inventory. No prices, costs or reports.',
    'finance' => 'Inventory and purchasing with costs, valuation and reports.',
    'owner' => 'Everything in the business; read-only on users and settings.',
    'admin' => 'Everything, including users, permissions and settings.',
];
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to Users', 'fallbackRoute' => 'users.index']) ?></div>
<div class="card form-medium">
    <div class="card-body">
        <form method="post" action="<?= e($editing ? route('users.update', ['id' => $user['id']]) : route('users.store')) ?>" novalidate>
            <?= csrf_field() ?>
            <?php if ($editing): ?><input type="hidden" name="_method" value="PUT"><?php endif; ?>
            <?php if ($editing): ?>
                <div class="mb-4"><div class="form-label">Username</div><div><code class="rounded bg-slate-100 px-1.5 py-0.5 text-sm"><?= e($v('username')) ?></code></div>
                    <div class="form-help">A username never changes, so the audit trail always shows who did what.</div></div>
            <?php else: ?>
                <?= View::component('form_field', ['name' => 'username', 'label' => 'Username', 'value' => '', 'required' => true,
                    'help' => '3–50 letters, digits, dashes or underscores. Used to sign in; it cannot be changed later.',
                    'attrs' => ['maxlength' => 50, 'autocomplete' => 'off', 'pattern' => '[A-Za-z0-9_\-]{3,50}', 'autocapitalize' => 'none']]) ?>
            <?php endif; ?>
            <?= View::component('form_field', ['name' => 'full_name', 'label' => 'Full name', 'value' => $v('full_name'), 'required' => true, 'attrs' => ['maxlength' => 120]]) ?>
            <?= View::component('form_field', ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'value' => $v('email'), 'required' => true, 'attrs' => ['maxlength' => 190]]) ?>
            <fieldset class="mb-4">
                <legend class="form-label">Role <span class="text-red-600" aria-hidden="true">*</span></legend>
                <?php if ($isSelf): ?>
                    <input type="hidden" name="role" value="<?= e($v('role')) ?>">
                    <div class="text-sm font-semibold"><?= e($roles[$v('role')] ?? $v('role')) ?></div>
                    <div class="form-help">You cannot change your own role. Another Admin can.</div>
                <?php else: ?>
                    <?php $current = (string) old('role', $v('role') ?: 'warehouse'); ?>
                    <div class="space-y-2">
                    <?php foreach ($roles as $code => $name): ?>
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3 transition-colors hover:bg-slate-50" for="role-<?= e($code) ?>">
                            <input class="form-check mt-0.5" type="radio" name="role" id="role-<?= e($code) ?>" value="<?= e($code) ?>" <?= $current === $code ? 'checked' : '' ?>>
                            <span><span class="block text-sm font-semibold text-slate-900"><?= e($name) ?></span>
                                <span class="block text-xs text-slate-500"><?= e($roleHelp[$code] ?? '') ?></span></span>
                        </label>
                    <?php endforeach; ?>
                    </div>
                    <?php if (field_error('role')): ?><div class="form-error"><?= e(field_error('role')) ?></div><?php endif; ?>
                    <?php if ($editing): ?><div class="form-help">Changing the role signs the user out so they sign in again with the new access.</div><?php endif; ?>
                <?php endif; ?>
            </fieldset>
            <?php $businesses ??= []; if ($businesses !== []): $curBiz = (string) old('business_id', (string) ($user['business_id'] ?? \App\Core\Business::id() ?? 1)); ?>
            <div class="mb-4">
                <label class="form-label" for="field-business_id">Business</label>
                <select class="form-select" id="field-business_id" name="business_id">
                    <?php foreach ($businesses as $b): if ($b['is_active'] !== 1) { continue; } ?>
                        <option value="<?= e((string) $b['id']) ?>"<?= $curBiz === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['code'] . ' — ' . $b['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-help">Warehouse and Finance staff work only in this business. Owner and Admin can switch between MAIN and KMB from the top bar.</div>
                <?php if (field_error('business_id')): ?><div class="form-error"><?= e(field_error('business_id')) ?></div><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (!$editing): ?>
                <p class="mb-4 text-xs text-slate-500">A one-time password is generated and shown once on the next page. The user must choose their own password when they first sign in.</p>
            <?php endif; ?>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary"><?= $editing ? 'Save changes' : 'Add user' ?></button>
                <a class="btn btn-secondary" href="<?= e($editing ? route('users.show', ['id' => $user['id']]) : route('users.index')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
