<?php
/**
 * Labelled input with server-side error and help text.
 *
 * @var string $name
 * @var string $label
 * @var string|null $type        text | email | password | number | date | textarea
 * @var string|null $value       ignored for passwords
 * @var string|null $help
 * @var string|null $error       defaults to the flashed error for $name
 * @var bool|null $required
 * @var array<string, string|int>|null $attrs  extra attributes (escaped)
 */
$type = $type ?? 'text';
$id = 'field-' . preg_replace('/[^a-z0-9_-]/i', '-', $name);
$error = $error ?? field_error($name);
$value = $type === 'password' ? '' : (string) old($name, $value ?? '');
$help = $help ?? null;
$describedBy = trim(($help ? $id . '-help ' : '') . ($error ? $id . '-error' : ''));
$extra = '';
foreach (($attrs ?? []) as $k => $v) {
    $extra .= ' ' . e($k) . '="' . e($v) . '"';
}
?>
<div class="mb-4">
    <label class="form-label" for="<?= e($id) ?>"><?= e($label) ?><?php if (!empty($required)): ?> <span class="text-red-600" aria-hidden="true">*</span><?php endif; ?></label>
    <?php if ($type === 'textarea'): ?>
        <textarea class="form-textarea<?= $error ? ' input-error' : '' ?>" id="<?= e($id) ?>" name="<?= e($name) ?>"
            <?= !empty($required) ? 'required' : '' ?><?= $describedBy ? ' aria-describedby="' . e($describedBy) . '"' : '' ?><?= $extra ?>><?= e($value) ?></textarea>
    <?php else: ?>
        <input class="form-input<?= $error ? ' input-error' : '' ?>" type="<?= e($type) ?>" id="<?= e($id) ?>" name="<?= e($name) ?>"
               value="<?= e($value) ?>" <?= !empty($required) ? 'required' : '' ?><?= $error ? ' aria-invalid="true"' : '' ?>
               <?= $describedBy ? ' aria-describedby="' . e($describedBy) . '"' : '' ?><?= $extra ?>>
    <?php endif; ?>
    <?php if ($error): ?><div class="form-error" id="<?= e($id) ?>-error"><?= e($error) ?></div><?php endif; ?>
    <?php if (!empty($help)): ?><div class="form-help" id="<?= e($id) ?>-help"><?= e($help) ?></div><?php endif; ?>
</div>
