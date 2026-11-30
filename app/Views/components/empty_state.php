<?php
/**
 * @var string $title
 * @var string|null $text
 * @var string|null $icon
 */
?>
<div class="empty-state">
    <div class="empty-icon"><?= icon($icon ?? 'list') ?></div>
    <p class="empty-title"><?= e($title) ?></p>
    <?php if (!empty($text)): ?><p class="empty-text"><?= e($text) ?></p><?php endif; ?>
</div>
