<?php
/**
 * Dashboard figure.
 *
 * @var string $label
 * @var string $value    already formatted (e.g. peso(...) or number_format(...))
 * @var string|null $hint
 * @var string|null $icon
 * @var string|null $tone  primary | success | warning | danger | neutral
 * @var string|null $href  optional link (only if the target page exists)
 */
$tone = in_array($tone ?? '', ['primary', 'success', 'warning', 'danger', 'neutral'], true) ? $tone : 'primary';
?>
<div class="stat-card stat-<?= e($tone) ?><?= !empty($href) ? ' relative' : '' ?>">
    <div class="flex items-start gap-3">
        <?php if (!empty($icon)): ?><span class="stat-icon"><?= icon($icon) ?></span><?php endif; ?>
        <div class="min-w-0">
            <div class="stat-label"><?= e($label) ?></div>
            <div class="stat-value"><?= e($value) ?></div>
            <?php if (!empty($hint)): ?><div class="stat-hint"><?= e($hint) ?></div><?php endif; ?>
            <?php if (!empty($href)): ?><a class="absolute inset-0 rounded-2xl" href="<?= e($href) ?>"><span class="sr-only">Open <?= e($label) ?></span></a><?php endif; ?>
        </div>
    </div>
</div>
