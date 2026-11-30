<?php
/**
 * Responsive data table. Values are escaped here; a column may supply a
 * 'render' callable that returns TRUSTED HTML (it must escape its own data).
 *
 * @var list<array{key: string, label: string, align?: string, render?: callable, class?: string}> $columns
 * @var list<array<string, mixed>> $rows
 * @var string|null $empty   message when there are no rows
 * @var string|null $caption visually hidden caption for screen readers
 */
?>
<div class="table-wrap">
    <table class="table app-table">
        <?php if (!empty($caption)): ?><caption class="sr-only"><?= e($caption) ?></caption><?php endif; ?>
        <thead>
        <tr>
            <?php foreach ($columns as $col): ?>
                <th scope="col" class="<?= e(($col['align'] ?? '') === 'end' ? 'text-right' : '') ?> <?= e($col['class'] ?? '') ?>"><?= e($col['label']) ?></th>
            <?php endforeach; ?>
        </tr>
        </thead>
        <tbody>
        <?php if ($rows === []): ?>
            <tr><td colspan="<?= count($columns) ?>" class="py-8 text-center text-slate-500"><?= e($empty ?? 'Nothing to show yet.') ?></td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $row): ?>
            <tr>
                <?php foreach ($columns as $col): ?>
                    <td class="<?= e(($col['align'] ?? '') === 'end' ? 'num' : '') ?> <?= e($col['class'] ?? '') ?>" data-label="<?= e($col['label']) ?>">
                        <div class="cell"><?= isset($col['render']) ? ($col['render'])($row) : e($row[$col['key']] ?? '') ?></div>
                    </td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
