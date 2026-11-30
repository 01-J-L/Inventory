<?php
/**
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var array<string, string> $roles
 * @var list<array<string, mixed>> $requests
 * @var bool $canManage
 * @var int $adminCount
 */
use App\Core\View;
use App\Services\AccountService;
?>
<div class="mb-4 flex flex-wrap items-center gap-2">
    <?php if (!$canManage): ?><span class="badge badge-neutral">Read-only</span><?php endif; ?>
    <span class="text-sm text-slate-500"><?= e(number_format($pager['total'])) ?> accounts · <?= e((string) $adminCount) ?> active <?= $adminCount === 1 ? 'Admin' : 'Admins' ?></span>
    <div class="ms-auto flex flex-wrap gap-2">
        <a class="btn btn-secondary" href="<?= e(route('permissions.index')) ?>"><?= icon('shield') ?>Roles and permissions</a>
        <?php if ($canManage): ?>
            <a class="btn btn-primary" href="<?= e(route('users.create')) ?>"><?= icon('plus') ?>Add user</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($requests !== []): ?>
<div class="alert alert-warning mb-4">
    <div>
        <div class="font-semibold">Password-reset requests</div>
        <ul class="mt-1 list-inside list-disc text-sm">
            <?php foreach ($requests as $r): ?>
            <li><a class="font-semibold underline" href="<?= e(route('users.show', ['id' => $r['user_id']])) ?>"><?= e($r['full_name'] . ' (' . $r['username'] . ')') ?></a>
                asked on <?= e(local_datetime($r['requested_at'], 'M j, g:i A')) ?><?= (int) $r['times'] > 1 ? ' (' . (int) $r['times'] . ' times)' : '' ?>.
                <?= $canManage ? 'Open the account to give a reset link or a one-time password.' : '' ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
</div>
<?php endif; ?>

<?= View::component('filters', ['route' => 'users.index', 'query' => $query, 'fields' => [
    ['name' => 'q', 'label' => 'Search name, username or email', 'type' => 'search'],
    ['name' => 'role', 'label' => 'Role', 'type' => 'select', 'options' => ['' => 'All roles'] + $roles],
    ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'Any'] + AccountService::STATUSES],
]]) ?>
<div class="card overflow-hidden">
    <?= View::component('data_table', [
        'caption' => 'User accounts',
        'empty' => 'No accounts match these filters.',
        'columns' => [
            ['key' => 'full_name', 'label' => 'Name', 'render' => static fn ($u) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('users.show', ['id' => $u['id']])) . '">' . e($u['full_name']) . '</a><div class="mt-0.5 text-xs text-slate-500">' . e($u['username']) . '</div>'],
            ['key' => 'email', 'label' => 'Email'],
            ['key' => 'role_name', 'label' => 'Role'],
            ['key' => 'status', 'label' => 'Status', 'render' => static fn ($u) => user_status_badges($u)],
            ['key' => 'last_login_at', 'label' => 'Last sign-in', 'class' => 'whitespace-nowrap', 'render' => static fn ($u) => $u['last_login_at'] ? e(local_datetime($u['last_login_at'], 'M j, Y g:i A')) : '<span class="text-slate-500">Never</span>'],
        ],
        'rows' => $pager['data'],
    ]) ?>
    <div class="border-t border-slate-100 px-5 py-3"><?= View::component('pagination', ['pager' => $pager, 'route' => 'users.index', 'query' => $query]) ?></div>
</div>
<p class="mt-3 text-xs text-slate-500">Accounts are never deleted, so their history stays in the audit trail: deactivate them instead. The last active Admin cannot be deactivated or moved to another role.</p>
