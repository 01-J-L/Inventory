<?php
/**
 * @var bool $ready
 * @var list<array{group: string, name: string, status: string, detail: string}> $checks
 * @var array{pass: int, warn: int, fail: int} $counts
 */
use App\Core\View;
$labels = ['pass' => 'Pass', 'warn' => 'Warning', 'fail' => 'Fail'];
$classes = ['pass' => 'badge-success', 'warn' => 'badge-warning', 'fail' => 'badge-danger'];
$groups = [];
foreach ($checks as $check) {
    $groups[$check['group']][] = $check;
}
?>
<div class="alert <?= $ready ? 'alert-success' : 'alert-danger' ?> mb-4">
    <?= icon($ready ? 'check' : 'alert') ?>
    <div>
        <div class="font-semibold"><?= $ready ? 'Ready: PHP can reach the database' : 'Not ready: fix the failed checks below' ?></div>
        <div class="mt-1 text-xs">
            <?= e($counts['pass']) ?> passed · <?= e($counts['warn']) ?> warnings · <?= e($counts['fail']) ?> failed ·
            checked <?= e(now_local()->format('M j, Y g:i:s A')) ?>.
            JSON: <a class="font-semibold underline" href="<?= e(route('health', ['format' => 'json'])) ?>">/health?format=json</a>
        </div>
    </div>
</div>
<div class="grid gap-4 2xl:grid-cols-2">
<?php foreach ($groups as $group => $items): ?>
    <div>
        <div class="card h-full overflow-hidden">
            <div class="card-header"><h2 class="section-title"><?= e($group) ?></h2></div>
            <?= View::component('data_table', [
                'caption' => $group . ' checks',
                'columns' => [
                    ['key' => 'name', 'label' => 'Check'],
                    ['key' => 'status', 'label' => 'Result', 'render' => static fn ($i) => '<span class="badge ' . e($classes[$i['status']] ?? 'badge-neutral') . '">' . e($labels[$i['status']] ?? $i['status']) . '</span>'],
                    ['key' => 'detail', 'label' => 'Detail'],
                ],
                'rows' => $items,
            ]) ?>
        </div>
    </div>
<?php endforeach; ?>
</div>
