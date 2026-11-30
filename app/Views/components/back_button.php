<?php
/**
 * Consistent top-left navigation for Add / Edit / Register / Record pages.
 *
 * @var string $label
 * @var string|null $fallbackRoute
 * @var array<string, string|int> $fallbackParams
 */
$label = $label ?? 'Back';
$fallbackRoute = $fallbackRoute ?? null;
$fallbackParams = $fallbackParams ?? [];
$href = back_url($fallbackRoute, $fallbackParams);
?>
<a class="btn btn-secondary btn-sm back-button" href="<?= e($href) ?>"><?= e('← ' . $label) ?></a>
