<?php
/**
 * @var array<string, mixed> $user
 * @var list<array<string, mixed>> $history
 * @var list<array<string, mixed>> $sessions
 * @var int $currentSessionId
 * @var array<string, array{label: string, level: string}> $access
 */
use App\Core\View;
?>
<div class="grid gap-4 xl:grid-cols-5">
    <div class="space-y-4 xl:col-span-2">
        <div class="card">
            <div class="card-header"><h2 class="section-title">Profile</h2></div>
            <div class="card-body">
                <dl class="details-list">
                    <dt>Name</dt><dd><?= e($user['full_name']) ?></dd>
                    <dt>Username</dt><dd><?= e($user['username']) ?></dd>
                    <dt>Email</dt><dd><?= e($user['email']) ?></dd>
                    <dt>Role</dt><dd><?= e($user['role_name']) ?></dd>
                    <dt>Last sign-in</dt><dd><?= e(local_datetime($user['last_login_at'])) ?: 'Never' ?></dd>
                    <dt>Password changed</dt><dd><?= e(local_datetime($user['password_changed_at'])) ?: 'Not yet' ?></dd>
                </dl>
                <p class="mt-4 text-xs text-slate-500">To change your name, email or role, ask an Administrator.</p>
                <a class="btn btn-primary mt-3" href="<?= e(route('account.password')) ?>">Change password</a>
            </div>
        </div>

        <div class="card overflow-hidden">
            <div class="card-header"><h2 class="section-title">Your access</h2></div>
            <div class="px-5 pt-4">
                <p class="text-xs text-slate-500">What the <strong class="text-slate-700"><?= e($user['role_name']) ?></strong> role can do. Only an Administrator can change roles.</p>
            </div>
            <?= View::component('data_table', [
                'caption' => 'Access level per module',
                'columns' => [
                    ['key' => 'label', 'label' => 'Module'],
                    ['key' => 'level', 'label' => 'Access', 'render' => static fn ($m) => match ($m['level']) {
                        'full' => '<span class="badge badge-success">Full access</span>',
                        'read' => '<span class="badge badge-warning">Read-only</span>',
                        default => '<span class="badge badge-neutral">No access</span>',
                    }],
                ],
                'rows' => array_values($access),
            ]) ?>
        </div>
    </div>

    <div class="space-y-4 xl:col-span-3">
        <div class="card overflow-hidden">
            <div class="card-header">
                <h2 class="section-title">Where you're signed in</h2>
                <?php if (count($sessions) > 1): ?>
                <form method="post" action="<?= e(route('account.sessions.revoke')) ?>" class="m-0"
                      data-confirm="Sign out of every other device? You will stay signed in here." data-confirm-button="Sign out others">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-secondary btn-sm">Sign out other sessions</button>
                </form>
                <?php endif; ?>
            </div>
            <?= View::component('data_table', [
                'caption' => 'Active sessions',
                'columns' => [
                    ['key' => 'user_agent', 'label' => 'Device', 'render' => static fn ($s) => e(device_label($s['user_agent']))
                        . ((int) $s['id'] === $currentSessionId ? ' <span class="badge badge-success">This device</span>' : '')],
                    ['key' => 'ip_address', 'label' => 'IP address'],
                    ['key' => 'created_at', 'label' => 'Signed in', 'render' => static fn ($s) => e(local_datetime($s['created_at'], 'M j, g:i A'))],
                    ['key' => 'last_seen_at', 'label' => 'Last active', 'render' => static fn ($s) => e(local_datetime($s['last_seen_at'], 'M j, g:i A'))],
                ],
                'rows' => $sessions,
            ]) ?>
        </div>

        <div class="card overflow-hidden">
            <div class="card-header">
                <h2 class="section-title">Recent sign-in activity</h2>
                <a class="text-sm font-semibold text-brand-700 hover:underline" href="<?= e(route('account.activity')) ?>">See all</a>
            </div>
            <?= View::component('data_table', [
                'caption' => 'Recent sign-in attempts',
                'empty' => 'No sign-in activity yet.',
                'columns' => [
                    ['key' => 'attempted_at', 'label' => 'When', 'render' => static fn ($h) => e(local_datetime($h['attempted_at'], 'M j, g:i A'))],
                    ['key' => 'success', 'label' => 'Result', 'render' => static fn ($h) => login_result_badge($h['success'], $h['failure_reason'])],
                    ['key' => 'ip_address', 'label' => 'IP address'],
                    ['key' => 'user_agent', 'label' => 'Device', 'render' => static fn ($h) => e(device_label($h['user_agent']))],
                ],
                'rows' => array_slice($history, 0, 8),
            ]) ?>
        </div>
    </div>
</div>
