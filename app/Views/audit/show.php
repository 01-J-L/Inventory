<?php
/** @var array<string, mixed> $entry */
$before = json_decode((string) $entry['before_json'], true);
$after = json_decode((string) $entry['after_json'], true);
$before = is_array($before) ? $before : [];
$after = is_array($after) ? $after : [];
$keys = array_unique(array_merge(array_keys($before), array_keys($after)));
$show = static function (mixed $v): string {
    if ($v === null) {
        return '<span class="text-slate-500">(empty)</span>';
    }
    if (is_array($v)) {
        return '<pre class="mb-0 whitespace-pre-wrap break-words rounded-lg bg-slate-50 p-2 text-xs">' . e((string) json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';
    }
    return e(is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v);
};
?>
<div class="mb-4"><a class="btn btn-secondary" href="<?= e(route('audit.index')) ?>">Audit trail</a></div>
<div class="grid gap-4 xl:grid-cols-5">
    <div class="xl:col-span-2">
        <div class="card h-full"><div class="card-body">
            <dl class="details-list">
                <dt>Action</dt><dd><code class="rounded bg-slate-100 px-1.5 py-0.5 text-xs"><?= e($entry['action']) ?></code></dd>
                <dt>User</dt><dd><?= $entry['user_name'] ? e($entry['user_name'] . ' (' . $entry['username'] . ')') : 'System' ?></dd>
                <dt>Date and time</dt><dd><?= e(local_datetime($entry['created_at'], 'M j, Y g:i:s A')) ?></dd>
                <dt>Affected record</dt><dd><?= e(trim(($entry['entity_type'] ?? '') . ' #' . ($entry['entity_id'] ?? ''), ' #')) ?: '—' ?></dd>
                <dt>IP address</dt><dd><?= e($entry['ip_address'] ?? '—') ?></dd>
                <dt>Browser</dt><dd class="break-words text-xs"><?= e($entry['user_agent'] ?? '—') ?></dd>
            </dl>
        </div></div>
    </div>
    <div class="xl:col-span-3">
        <div class="card h-full overflow-hidden">
            <div class="card-header"><h2 class="section-title">Change details</h2></div>
            <?php if ($keys === []): ?>
                <div class="card-body text-sm text-slate-500">No details recorded for this action.</div>
            <?php else: ?>
            <div class="table-wrap">
                <table class="table app-table">
                    <caption class="sr-only">Fields before and after</caption>
                    <thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead>
                    <tbody>
                    <?php foreach ($keys as $k): ?>
                        <tr>
                            <td data-label="Field"><div class="cell font-semibold"><?= e((string) $k) ?></div></td>
                            <td data-label="Before"><div class="cell"><?= array_key_exists($k, $before) ? $show($before[$k]) : '<span class="text-slate-500">—</span>' ?></div></td>
                            <td data-label="After"><div class="cell"><?= array_key_exists($k, $after) ? $show($after[$k]) : '<span class="text-slate-500">—</span>' ?></div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
