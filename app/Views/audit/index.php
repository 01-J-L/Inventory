<?php
/**
 * @var array<string, mixed> $pager
 * @var array<string, string> $query
 * @var array<string, mixed> $options
 * @var bool $canExport
 * @var bool $xlsx
 */
use App\Core\View;
use App\Services\ReportService;

$actionOptions = ['' => 'All actions', 'auth.' => 'Sign-ins and sign-outs', 'auth.login_failed' => '  Failed sign-ins only', 'user.' => 'User accounts',
    'permissions.changed' => 'Permission changes', 'setting.changed' => 'Settings changes', 'product.' => 'Products', 'inventory.adjusted' => 'Stock adjustments',
    'purchase.' => 'Purchases', 'access.denied' => 'Access denied', 'report.exported' => 'Report exports'];
foreach ($options['actions'] as $a) {
    $actionOptions[$a] ??= $a;
}
$userOptions = ['' => 'Everyone', '0' => 'System'] + array_column(array_map(static fn ($u) => ['id' => (string) $u['id'], 'label' => $u['full_name'] . ' (' . $u['username'] . ')'], $options['users']), 'label', 'id');
$exportUrl = static fn (string $format): string => route('audit.export') . '?' . http_build_query($query + ['format' => $format]);
?>
<div class="no-print mb-4 flex flex-wrap items-center gap-2">
    <span class="text-sm text-slate-500"><?= e(number_format($pager['total'])) ?> entries</span>
    <div class="ms-auto flex flex-wrap gap-2">
        <button type="button" class="btn btn-secondary" data-print><?= icon('printer') ?>Print</button>
        <?php if ($canExport): ?>
            <a class="btn btn-secondary" href="<?= e($exportUrl('csv')) ?>">Export CSV</a>
            <?php if ($xlsx): ?><a class="btn btn-primary" href="<?= e($exportUrl('xlsx')) ?>">Export Excel</a><?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<div class="print-only mb-4"><h1 class="text-xl font-bold">Audit trail</h1><div class="text-xs text-slate-500">Printed <?= e(now_local()->format('M j, Y g:i A')) ?> by <?= e(currentUser()['full_name'] ?? '') ?></div></div>
<div class="no-print mb-4">
    <?= View::component('filters', ['route' => 'audit.index', 'query' => $query, 'fields' => [
        ['name' => 'q', 'label' => 'Search change details', 'type' => 'search'],
        ['name' => 'user', 'label' => 'User', 'type' => 'select', 'options' => $userOptions],
        ['name' => 'action', 'label' => 'Action', 'type' => 'select', 'options' => $actionOptions],
        ['name' => 'entity', 'label' => 'Record type', 'type' => 'select', 'options' => ['' => 'All'] + array_combine($options['entities'], $options['entities'])],
        ['name' => 'entity_id', 'label' => 'Record #', 'type' => 'search'],
        ['name' => 'from', 'label' => 'From', 'type' => 'date'],
        ['name' => 'to', 'label' => 'To', 'type' => 'date'],
    ]]) ?>
</div>
<div class="card overflow-hidden">
    <?= View::component('data_table', [
        'caption' => 'Audit trail',
        'empty' => 'No audit entries match these filters.',
        'columns' => [
            ['key' => 'created_at', 'label' => 'Date and time', 'class' => 'whitespace-nowrap', 'render' => static fn ($a) => '<a class="font-semibold text-brand-700 hover:underline" href="' . e(route('audit.show', ['id' => $a['id']])) . '">' . e(local_datetime($a['created_at'], 'M j, Y g:i:s A')) . '</a>'],
            ['key' => 'user', 'label' => 'User', 'render' => static fn ($a) => $a['user_name'] ? e($a['user_name']) . '<div class="mt-0.5 text-xs text-slate-500">' . e($a['username']) . '</div>' : '<span class="text-slate-500">System</span>'],
            ['key' => 'action', 'label' => 'Action', 'render' => static fn ($a) => '<code class="text-xs font-semibold' . (str_contains($a['action'], 'failed') || str_contains($a['action'], 'denied') || str_contains($a['action'], 'voided') || str_contains($a['action'], 'reversed') ? ' text-red-600' : ' text-slate-700') . '">' . e($a['action']) . '</code>'],
            ['key' => 'record', 'label' => 'Affected record', 'render' => static fn ($a) => e(trim(($a['entity_type'] ?? '') . ' #' . ($a['entity_id'] ?? ''), ' #')) ?: '<span class="text-slate-500">—</span>'],
            ['key' => 'changes', 'label' => 'Change details', 'render' => static fn ($a) => '<span class="text-xs">' . e(ReportService::describeChange($a['before_json'], $a['after_json'], 220)) . '</span>'],
        ],
        'rows' => $pager['data'],
    ]) ?>
    <div class="no-print border-t border-slate-100 px-5 py-3"><?= View::component('pagination', ['pager' => $pager, 'route' => 'audit.index', 'query' => $query]) ?></div>
</div>
<p class="mt-3 text-xs text-slate-500">Audit entries are written automatically and cannot be edited or deleted by anyone, including the Administrator (database triggers). Times are in <?= e(config("app.timezone")) ?> time.</p>
