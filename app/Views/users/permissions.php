<?php
/**
 * @var array{roles: array<string, string>, modules: array<string, list<array{code: string, description: string}>>, grants: array<string, list<string>>, defaults: array<string, list<string>>} $matrix
 * @var array<string, array{extra: list<string>, missing: list<string>}> $differences
 * @var bool $canManage
 */
use App\Services\PermissionAdminService;
use App\Services\PermissionService;

$roles = $matrix['roles'];
$levelLabel = [PermissionService::NONE => 'No access', PermissionService::READ => 'Read-only', PermissionService::FULL => 'Full access'];
$levelClass = [PermissionService::NONE => 'badge-neutral', PermissionService::READ => 'badge-info', PermissionService::FULL => 'badge-success'];
$moduleLabels = [
    'inventory' => 'Inventory', 'items' => 'Products and suppliers', 'purchases' => 'Stock-in / purchases',
    'reports' => 'Reports and audit', 'admin' => 'Users and settings',
];
$hiddenModuleKeys = ['sales', 'distributor_profit', 'finance'];
$hiddenMatrixLabels = ['Create Sales Orders', 'Distributor Profit Visibility', 'Expense & Funds Management'];
$visibleMatrix = array_diff_key($matrix['modules'], array_flip($hiddenMatrixLabels));
$hiddenCodes = [];
foreach (array_intersect_key($matrix['modules'], array_flip($hiddenMatrixLabels)) as $perms) {
    foreach ($perms as $p) {
        $hiddenCodes[] = $p['code'];
    }
}
$levels = [];
foreach ($roles as $code => $name) {
    $levels[$code] = array_diff_key(PermissionService::moduleLevels($matrix['grants'][$code]), array_flip($hiddenModuleKeys));
}
$firstRole = array_key_first($roles);
?>
<div class="mb-4 flex flex-wrap items-center gap-2">
    <a class="btn btn-secondary" href="<?= e(route('users.index')) ?>">Users</a>
    <?php if (!$canManage): ?><span class="badge badge-neutral">Read-only</span><?php endif; ?>
    <?php if ($differences === []): ?>
        <span class="badge badge-success">Matches the permission matrix</span>
    <?php else: ?>
        <span class="badge badge-warning">Changed from the permission matrix: <?= e(implode(', ', array_map(static fn ($r) => $roles[$r], array_keys($differences)))) ?></span>
        <?php if ($canManage): ?>
        <form method="post" class="m-0 ms-auto" action="<?= e(route('permissions.restore')) ?>"
            data-confirm="Put every role back to the permission matrix from the project brief?" data-confirm-button="Restore">
            <?= csrf_field() ?><button class="btn btn-secondary" type="submit">Restore the matrix</button></form>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="card mb-4 overflow-hidden">
    <div class="card-header"><h2 class="section-title">Access by module</h2></div>
    <div class="table-wrap">
        <table class="table app-table">
            <caption class="sr-only">Access level per module and role</caption>
            <thead><tr><th>Module</th><?php foreach ($roles as $name): ?><th><?= e($name) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ($levels[$firstRole] as $module => $info): ?>
                <tr><td data-label="Module"><div class="cell font-semibold"><?= e($moduleLabels[$module] ?? $info['label']) ?></div></td>
                <?php foreach ($roles as $code => $name): $lv = $levels[$code][$module]['level']; ?>
                    <td data-label="<?= e($name) ?>"><div class="cell"><span class="badge <?= e($levelClass[$lv]) ?>"><?= e($levelLabel[$lv]) ?></span></div></td>
                <?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card overflow-hidden">
    <div class="card-header"><h2 class="section-title">Permissions</h2></div>
    <?php if ($canManage): ?>
        <?php foreach ($roles as $code => $name): if ($code === 'admin') { continue; } ?>
            <form method="post" id="perm-form-<?= e($code) ?>" action="<?= e(route('permissions.update', ['role' => $code])) ?>"
                data-confirm="Save the permissions of <?= e($name) ?>? Everyone with this role gets the new access on their next click." data-confirm-button="Save">
                <?= csrf_field() ?><input type="hidden" name="_method" value="PUT">
                <?php foreach (array_intersect($hiddenCodes, $matrix['grants'][$code]) as $c): ?>
                    <input type="hidden" name="permissions[]" value="<?= e($c) ?>">
                <?php endforeach; ?>
            </form>
        <?php endforeach; ?>
    <?php endif; ?>
    <div class="table-wrap">
        <table class="table app-table perm-table">
            <caption class="sr-only">Permissions per role</caption>
            <thead><tr><th>Permission</th><?php foreach ($roles as $name): ?><th class="text-center"><?= e($name) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ($visibleMatrix as $module => $perms): ?>
                <tr class="bg-slate-50"><td colspan="<?= count($roles) + 1 ?>" class="text-xs font-semibold uppercase tracking-wide text-slate-500"><?= e($module) ?></td></tr>
                <?php foreach ($perms as $p): $c = $p['code']; ?>
                <tr>
                    <td data-label="Permission"><div class="cell"><code class="text-xs font-semibold"><?= e($c) ?></code><div class="mt-0.5 text-xs text-slate-500"><?= e($p['description']) ?></div></div></td>
                    <?php foreach ($roles as $code => $name):
                        $has = in_array($c, $matrix['grants'][$code], true);
                        $default = in_array($c, $matrix['defaults'][$code] ?? [], true);
                        $why = PermissionAdminService::blockedReason($code, $c);
                        $editable = $canManage && $why === null;
                        $id = 'perm-' . $code . '-' . str_replace('.', '-', $c);
                    ?>
                    <td data-label="<?= e($name) ?>" class="text-center"><div class="cell">
                        <input class="form-check" type="checkbox" id="<?= e($id) ?>" name="permissions[]" value="<?= e($c) ?>"
                            <?= $has ? 'checked' : '' ?> <?= $editable ? 'form="perm-form-' . e($code) . '"' : 'disabled' ?>
                            <?= $why !== null ? 'title="' . e($why) . '"' : '' ?>>
                        <label class="sr-only" for="<?= e($id) ?>"><?= e($name . ': ' . $c) ?></label>
                        <?php if ($has !== $default): ?><span class="badge badge-warning ms-1" title="Differs from the permission matrix"><?= $has ? 'added' : 'removed' ?></span><?php endif; ?>
                    </div></td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
            <?php if ($canManage): ?>
            <tfoot><tr><td></td>
                <?php foreach ($roles as $code => $name): ?>
                <td class="text-center"><?php if ($code === 'admin'): ?><span class="text-xs text-slate-500">Always all</span><?php else: ?>
                    <button class="btn btn-primary btn-sm" type="submit" form="perm-form-<?= e($code) ?>">Save <?= e($name) ?></button><?php endif; ?></td>
                <?php endforeach; ?>
            </tr></tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>
<ul class="mt-3 list-inside list-disc text-xs text-slate-500">
    <li>Greyed-out boxes cannot be changed: the Admin role always has everything, only the Admin may change users and settings, and Warehouse Staff can never be given access to prices, costs, money or reports.</li>
    <li>Changes apply on the affected users' next click and are recorded in the audit trail.</li>
    <li>Reinstalling the seed data (<code>php bin/migrate.php --seed</code>) also restores the matrix.</li>
</ul>
