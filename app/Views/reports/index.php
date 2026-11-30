<?php
/** @var array<string, list<array{slug: string, title: string, description: string}>> $groups */
?>
<div class="grid gap-4 lg:grid-cols-2 2xl:grid-cols-3">
    <?php foreach ($groups as $group => $items): ?>
    <div>
        <div class="card h-full overflow-hidden">
            <div class="card-header"><h2 class="section-title"><?= e($group) ?></h2></div>
            <div class="divide-y divide-slate-100">
                <?php foreach ($items as $r): ?>
                <a class="block px-5 py-4 transition-colors hover:bg-slate-50" href="<?= e(route('reports.show', ['report' => $r['slug']])) ?>">
                    <div class="font-semibold text-slate-900"><?= e($r['title']) ?></div>
                    <div class="mt-0.5 text-xs text-slate-500"><?= e($r['description']) ?></div>
                </a>
                <?php endforeach; ?>
                <?php if ($group === 'Audit' && hasPermission('audit.view')): ?>
                <a class="block px-5 py-4 transition-colors hover:bg-slate-50" href="<?= e(route('audit.index')) ?>">
                    <div class="font-semibold text-slate-900">Audit trail</div>
                    <div class="mt-0.5 text-xs text-slate-500">Every recorded action: who, what, which record, when and what changed.</div>
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<p class="mt-4 text-xs text-slate-500">Every report can be printed. <?= hasPermission('reports.export') ? 'You can also export them to Excel or CSV.' : 'Exporting to Excel or CSV is limited to the Owner and the Administrator.' ?></p>
