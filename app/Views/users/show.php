<?php
/**
 * @var array<string, mixed> $user
 * @var array<string, mixed> $history
 * @var array<string, string> $query
 * @var list<array<string, mixed>> $sessions
 * @var list<array<string, mixed>>|null $didAudit
 * @var list<array<string, mixed>>|null $aboutAudit
 * @var bool $canManage
 * @var bool $isSelf
 * @var bool $isLastAdmin
 */
use App\Core\View;
use App\Services\ReportService;

$id = (int) $user['id'];
$active = (int) $user['is_active'] === 1;
$locked = !empty($user['locked_until']) && strtotime($user['locked_until'] . ' UTC') > time();
$auditList = static function (array $rows): string {
    if ($rows === []) {
        return '<div class="card-body text-sm text-slate-500">Nothing recorded yet.</div>';
    }
    $html = '<ul class="divide-y divide-slate-100">';
    foreach ($rows as $a) {
        $html .= '<li class="px-5 py-3"><div class="flex items-start justify-between gap-2"><a class="font-mono text-xs font-semibold text-brand-700 hover:underline" href="' . e(route('audit.show', ['id' => $a['id']])) . '">' . e($a['action']) . '</a>'
            . '<span class="shrink-0 text-xs text-slate-500">' . e(local_datetime($a['created_at'], 'M j, g:i A')) . '</span></div>'
            . '<div class="mt-0.5 truncate text-xs text-slate-500">' . e(ReportService::describeChange($a['before_json'], $a['after_json'], 120)) . '</div></li>';
    }
    return $html . '</ul>';
};
?>
<div class="mb-4 flex flex-wrap items-center gap-2">
    <?= user_status_badges($user) ?>
    <span class="badge badge-info"><?= e($user['role_name']) ?></span>
    <?php if ($isSelf): ?><span class="badge badge-neutral">This is you</span><?php endif; ?>
    <?php if ($canManage): ?>
    <div class="ms-auto flex flex-wrap gap-2">
        <a class="btn btn-primary" href="<?= e(route('users.edit', ['id' => $id])) ?>"><?= icon('edit') ?>Edit</a>
        <?php if ($locked): ?>
            <form method="post" class="m-0" action="<?= e(route('users.unlock', ['id' => $id])) ?>"><?= csrf_field() ?>
                <button class="btn btn-secondary" type="submit">Unlock</button></form>
        <?php endif; ?>
        <?php if (!$isSelf): ?>
            <?php if ($active): ?>
                <?php if ($isLastAdmin): ?>
                    <span class="btn btn-danger pointer-events-none opacity-50" aria-disabled="true" title="Create or activate another Admin first">Deactivate</span>
                <?php else: ?>
                    <form method="post" class="m-0" action="<?= e(route('users.status', ['id' => $id])) ?>"
                        data-confirm="Deactivate <?= e($user['full_name']) ?>? They are signed out at once and cannot sign in. Their history is kept." data-confirm-button="Deactivate">
                        <?= csrf_field() ?><input type="hidden" name="status" value="inactive">
                        <button class="btn btn-danger" type="submit">Deactivate</button></form>
                <?php endif; ?>
            <?php else: ?>
                <form method="post" class="m-0" action="<?= e(route('users.status', ['id' => $id])) ?>"><?= csrf_field() ?>
                    <input type="hidden" name="status" value="active"><button class="btn btn-secondary" type="submit">Activate</button></form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php elseif (!$canManage): ?>
    <span class="badge badge-neutral ms-auto">Read-only</span>
    <?php endif; ?>
</div>
<?php if ($isLastAdmin && $canManage): ?>
<div class="alert alert-info mb-4">This is the only active Admin, so it cannot be deactivated or moved to another role. Add a second Admin first.</div>
<?php endif; ?>

<div class="mb-4 grid gap-4 xl:grid-cols-5">
    <div class="xl:col-span-2">
        <div class="card h-full"><div class="card-header"><h2 class="section-title">Account</h2></div><div class="card-body">
            <dl class="details-list">
                <dt>Username</dt><dd><code class="rounded bg-slate-100 px-1.5 py-0.5 text-xs"><?= e($user['username']) ?></code></dd>
                <dt>Email</dt><dd><?= e($user['email']) ?></dd>
                <dt>Role</dt><dd><?= e($user['role_name']) ?></dd>
                <dt>Last sign-in</dt><dd><?= $user['last_login_at'] ? e(local_datetime($user['last_login_at'], 'M j, Y g:i A') . ' from ' . ($user['last_login_ip'] ?? '?')) : 'Never' ?></dd>
                <dt>Password changed</dt><dd><?= $user['password_changed_at'] ? e(local_datetime($user['password_changed_at'], 'M j, Y g:i A')) : '—' ?></dd>
                <dt>Failed sign-ins in a row</dt><dd><?= e((string) $user['failed_login_count']) ?><?= $locked ? ' · locked until ' . e(local_datetime($user['locked_until'], 'g:i A')) : '' ?></dd>
                <dt>Created</dt><dd><?= e(local_datetime($user['created_at'], 'M j, Y')) ?><?= $user['created_by_name'] ? ' by ' . e($user['created_by_name']) : '' ?></dd>
                <?php if (!$active && $user['deactivated_at']): ?><dt>Deactivated</dt><dd><?= e(local_datetime($user['deactivated_at'], 'M j, Y g:i A')) ?></dd><?php endif; ?>
            </dl>
        </div></div>
    </div>
    <div class="xl:col-span-3">
        <div class="card h-full">
            <div class="card-header"><h2 class="section-title">Password and sessions</h2></div>
            <div class="card-body">
                <?php if ($canManage && !$isSelf && $active): ?>
                <div class="mb-3 flex flex-wrap gap-2">
                    <form method="post" class="m-0" action="<?= e(route('users.reset_link', ['id' => $id])) ?>"><?= csrf_field() ?>
                        <button class="btn btn-secondary" type="submit">Create reset link</button></form>
                    <form method="post" class="m-0" action="<?= e(route('users.password', ['id' => $id])) ?>"
                        data-confirm="Replace <?= e($user['full_name']) ?>'s password with a one-time password? They are signed out everywhere and must choose a new password at next sign-in." data-confirm-button="Reset password">
                        <?= csrf_field() ?><button class="btn btn-danger" type="submit">Reset password now</button></form>
                    <?php if ($sessions !== []): ?>
                    <form method="post" class="m-0" action="<?= e(route('users.sign_out', ['id' => $id])) ?>" data-confirm="Sign <?= e($user['full_name']) ?> out on every device?" data-confirm-button="Sign out">
                        <?= csrf_field() ?><button class="btn btn-secondary" type="submit">Sign out everywhere</button></form>
                    <?php endif; ?>
                </div>
                <p class="mb-4 text-xs text-slate-500">A <strong>reset link</strong> lets them choose a password themselves; their old one keeps working until they use it. <strong>Reset password now</strong> replaces it immediately with a one-time password.</p>
                <?php elseif ($isSelf && $canManage): ?>
                <p class="mb-4 text-xs text-slate-500">For your own password and sessions, use <a class="font-semibold text-brand-700 hover:underline" href="<?= e(route('account')) ?>">My account</a>.</p>
                <?php endif; ?>
                <h3 class="mb-2 text-sm font-semibold text-slate-900">Signed in on <?= count($sessions) ?> <?= count($sessions) === 1 ? 'device' : 'devices' ?></h3>
                <?php if ($sessions === []): ?>
                    <p class="mb-0 text-sm text-slate-500">No active sessions.</p>
                <?php else: ?>
                <ul class="space-y-1 text-sm text-slate-600">
                    <?php foreach ($sessions as $s): ?>
                    <li><?= e(device_label($s['user_agent'])) ?> · <?= e($s['ip_address'] ?? '?') ?> · last active <?= e(local_datetime($s['last_seen_at'], 'M j, g:i A')) ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4 overflow-hidden" id="login-history">
    <div class="card-header"><h2 class="section-title">Login history</h2></div>
    <div class="card-body">
        <?= View::component('filters', ['route' => 'users.show', 'routeParams' => ['id' => $id], 'query' => $query, 'fields' => [
            ['name' => 'q', 'label' => 'Search IP address or browser', 'type' => 'search'],
            ['name' => 'result', 'label' => 'Result', 'type' => 'select', 'options' => ['all' => 'All', 'success' => 'Signed in', 'failed' => 'Failed']],
            ['name' => 'from', 'label' => 'From', 'type' => 'date'],
            ['name' => 'to', 'label' => 'To', 'type' => 'date'],
        ]]) ?>
    </div>
    <?= View::component('data_table', [
        'caption' => 'Sign-in attempts for ' . $user['username'],
        'empty' => 'No sign-in attempts match.',
        'columns' => [
            ['key' => 'attempted_at', 'label' => 'When', 'class' => 'whitespace-nowrap', 'render' => static fn ($r) => e(local_datetime($r['attempted_at'], 'M j, Y g:i A'))],
            ['key' => 'success', 'label' => 'Result', 'render' => static fn ($r) => login_result_badge($r['success'], $r['failure_reason'])],
            ['key' => 'ip_address', 'label' => 'IP address'],
            ['key' => 'user_agent', 'label' => 'Device', 'render' => static fn ($r) => e(device_label($r['user_agent']))],
        ],
        'rows' => $history['data'],
    ]) ?>
    <div class="border-t border-slate-100 px-5 py-3"><?= View::component('pagination', ['pager' => $history, 'route' => 'users.show', 'query' => $query + ['id' => $id]]) ?></div>
</div>

<?php if ($didAudit !== null): ?>
<div class="grid gap-4 xl:grid-cols-2">
    <div>
        <div class="card h-full overflow-hidden">
            <div class="card-header flex items-center gap-2"><h2 class="section-title">What <?= e($user['full_name']) ?> did</h2>
                <a class="ms-auto text-xs font-semibold text-brand-700 hover:underline" href="<?= e(route('audit.index') . '?' . http_build_query(['user' => $id])) ?>">Full audit trail</a></div>
            <?= $auditList($didAudit) ?>
        </div>
    </div>
    <div>
        <div class="card h-full overflow-hidden">
            <div class="card-header flex items-center gap-2"><h2 class="section-title">Changes to this account</h2>
                <a class="ms-auto text-xs font-semibold text-brand-700 hover:underline" href="<?= e(route('audit.index') . '?' . http_build_query(['entity' => 'users', 'entity_id' => $id])) ?>">Full audit trail</a></div>
            <?= $auditList($aboutAudit) ?>
        </div>
    </div>
</div>
<?php endif; ?>
