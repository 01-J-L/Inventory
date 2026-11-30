<?php
/**
 * @var array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int} $pager
 * @var array<string, string> $query
 */
use App\Core\View;
?>
<p class="mb-4 text-sm text-slate-500">Every sign-in attempt with your username or email, including failed ones. Times are in <?= e(config("app.timezone")) ?> time.</p>
<?= View::component('filters', [
    'route' => 'account.activity',
    'query' => $query,
    'fields' => [
        ['name' => 'q', 'label' => 'Search IP address or browser', 'type' => 'search', 'placeholder' => 'e.g. 192.168 or Chrome'],
        ['name' => 'result', 'label' => 'Result', 'type' => 'select', 'options' => ['all' => 'All', 'success' => 'Signed in', 'failed' => 'Failed']],
        ['name' => 'from', 'label' => 'From', 'type' => 'date'],
        ['name' => 'to', 'label' => 'To', 'type' => 'date'],
    ],
]) ?>
<div class="card overflow-hidden">
    <?= View::component('data_table', [
        'caption' => 'Sign-in attempts',
        'empty' => $query === [] ? 'No sign-in activity yet.' : 'No sign-in attempts match these filters.',
        'columns' => [
            ['key' => 'attempted_at', 'label' => 'When', 'render' => static fn ($r) => e(local_datetime($r['attempted_at'], 'M j, Y g:i A'))],
            ['key' => 'success', 'label' => 'Result', 'render' => static fn ($r) => login_result_badge($r['success'], $r['failure_reason'])],
            ['key' => 'ip_address', 'label' => 'IP address'],
            ['key' => 'user_agent', 'label' => 'Device', 'render' => static fn ($r) => e(device_label($r['user_agent']))],
        ],
        'rows' => $pager['data'],
    ]) ?>
    <div class="border-t border-slate-100 px-5 py-3">
        <?= View::component('pagination', ['pager' => $pager, 'route' => 'account.activity', 'query' => $query]) ?>
    </div>
</div>
<p class="mt-3 text-xs text-slate-500">If you see a sign-in you don't recognise, change your password and tell your Administrator.</p>
