<?php
/**
 * Admin dashboard: accounts, sign-in security, access changes, system state.
 *
 * @var array<string, mixed> $user
 * @var array<string, mixed> $d
 */
use App\Core\View;
use App\Services\ReportService;

$totalActive = array_sum(array_map(static fn ($r) => (int) $r['active'], $d['users_by_role']));
?>
<p class="mb-5 text-sm text-slate-500">System administration for <strong class="text-slate-800"><?= e($user['full_name']) ?></strong>.</p>

<?php if ($d['pending_migrations'] !== []): ?>
    <div class="alert alert-warning mb-4">The database is missing <?= count($d['pending_migrations']) ?> update(s): <?= e(implode(', ', $d['pending_migrations'])) ?>.
        Back up, then run <code>php bin/migrate.php</code>.</div>
<?php endif; ?>

<div class="grid grid-cols-2 gap-4 xl:grid-cols-4">
    <div><?= View::component('stat_card', ['label' => 'Active users', 'value' => number_format($totalActive), 'icon' => 'users', 'tone' => 'primary',
        'hint' => number_format($d['must_change']) . ' must set a new password', 'href' => route('users.index')]) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Signed-in sessions', 'value' => number_format($d['active_sessions']), 'icon' => 'user-cog', 'tone' => 'neutral',
        'hint' => 'Seen in the last 12 hours']) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Failed sign-ins (24 h)', 'value' => number_format($d['failed_24h']), 'icon' => 'alert',
        'tone' => $d['failed_24h'] > 0 ? 'warning' : 'neutral', 'hint' => count($d['locked']) . ' account(s) locked now']) ?></div>
    <div><?= View::component('stat_card', ['label' => 'Access refused (7 days)', 'value' => number_format($d['denied_7d']), 'icon' => 'shield',
        'tone' => $d['denied_7d'] > 0 ? 'warning' : 'neutral', 'hint' => 'Pages opened without permission', 'href' => route('audit.index') . '?action=access.denied']) ?></div>
</div>

<div class="mt-6 grid gap-4 xl:grid-cols-2">
    <div class="card">
        <div class="card-header"><h2 class="section-title">Accounts by role</h2><a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e(route('permissions.index')) ?>">Permissions</a></div>
        <?= View::component('data_table', [
            'caption' => 'Users per role',
            'columns' => [
                ['key' => 'name', 'label' => 'Role'],
                ['key' => 'active', 'label' => 'Active', 'align' => 'end'],
                ['key' => 'total', 'label' => 'All (incl. deactivated)', 'align' => 'end'],
            ],
            'rows' => $d['users_by_role'],
        ]) ?>
    </div>
    <div class="card">
        <div class="card-header"><h2 class="section-title">Locked accounts</h2></div>
        <?= View::component('data_table', [
            'caption' => 'Accounts locked after failed sign-ins',
            'empty' => 'No account is locked.',
            'columns' => [
                ['key' => 'username', 'label' => 'User', 'render' => static fn ($r) => '<a class="hover:underline" href="' . e(route('users.show', ['id' => $r['id']])) . '">' . e($r['full_name']) . '</a><div class="text-xs text-slate-500">' . e($r['username'] . ' · ' . $r['role_name']) . '</div>'],
                ['key' => 'locked_until', 'label' => 'Locked until', 'render' => static fn ($r) => e(local_datetime($r['locked_until']))],
            ],
            'rows' => $d['locked'],
        ]) ?>
    </div>
</div>

<div class="mt-6 grid gap-4 xl:grid-cols-2">
    <div class="card">
        <div class="card-header"><h2 class="section-title">Recent failed sign-ins</h2></div>
        <?= View::component('data_table', [
            'caption' => 'Most recent failed sign-in attempts',
            'empty' => 'No failed sign-ins recorded.',
            'columns' => [
                ['key' => 'attempted_at', 'label' => 'When', 'render' => static fn ($r) => e(local_datetime($r['attempted_at']))],
                ['key' => 'identifier', 'label' => 'Typed username'],
                ['key' => 'ip_address', 'label' => 'IP'],
                ['key' => 'failure_reason', 'label' => 'Reason'],
            ],
            'rows' => $d['recent_failed'],
        ]) ?>
    </div>
    <div class="card">
        <div class="card-header"><h2 class="section-title">Recent user, permission and settings changes</h2><a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e(route('audit.index')) ?>">Audit trail</a></div>
        <?= View::component('data_table', [
            'caption' => 'Recent changes to accounts, permissions and settings',
            'empty' => 'No changes yet.',
            'columns' => [
                ['key' => 'created_at', 'label' => 'When', 'render' => static fn ($a) => e(local_datetime($a['created_at']))],
                ['key' => 'username', 'label' => 'By', 'render' => static fn ($a) => e((string) ($a['username'] ?? 'System'))],
                ['key' => 'action', 'label' => 'Action', 'render' => static fn ($a) => '<a class="hover:underline" href="' . e(route('audit.show', ['id' => $a['id']])) . '">' . e($a['action']) . '</a>'
                    . '<div class="text-xs text-slate-500">' . e(ReportService::describeChange($a['before_json'], $a['after_json'], 120)) . '</div>'],
            ],
            'rows' => $d['security_changes'],
        ]) ?>
    </div>
</div>
<p class="mt-4 text-xs text-slate-500"><a class="hover:underline" href="<?= e(route('health')) ?>">System check</a> · <a class="hover:underline" href="<?= e(route('settings.index')) ?>">Settings</a></p>
