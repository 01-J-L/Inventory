<?php
/**
 * Labelled select with server-side error.
 *
 * @var string $name
 * @var string $label
 * @var array<string|int, string> $options value => label
 * @var string|int|null $value
 * @var string|null $placeholder  first empty option, e.g. "None"
 * @var string|null $help
 * @var string|null $error
 * @var bool|null $required
 */
$id = 'field-' . preg_replace('/[^a-z0-9_-]/i', '-', $name);
$error = $error ?? field_error($name);
$current = (string) old($name, $value ?? '');
$help = $help ?? null;
?>
<div class="mb-4">
    <label class="form-label" for="<?= e($id) ?>"><?= e($label) ?><?php if (!empty($required)): ?> <span class="text-red-600" aria-hidden="true">*</span><?php endif; ?></label>
    <select class="form-select<?= $error ? ' input-error' : '' ?>" id="<?= e($id) ?>" name="<?= e($name) ?>"<?= !empty($required) ? ' required' : '' ?><?= !empty($disabled) ? ' disabled' : '' ?>
        <?= ($help || $error) ? ' aria-describedby="' . e(trim(($help ? $id . '-help ' : '') . ($error ? $id . '-error' : ''))) . '"' : '' ?>>
        <?php if (isset($placeholder)): ?><option value=""><?= e($placeholder) ?></option><?php endif; ?>
        <?php foreach ($options as $val => $text): ?>
            <option value="<?= e($val) ?>"<?= (string) $val === $current ? ' selected' : '' ?>><?= e($text) ?></option>
        <?php endforeach; ?>
    </select>
    <?php if ($error): ?><div class="form-error" id="<?= e($id) ?>-error"><?= e($error) ?></div><?php endif; ?>
    <?php if ($help): ?><div class="form-help" id="<?= e($id) ?>-help"><?= e($help) ?></div><?php endif; ?>
</div>
