<?php
/**
 * @var string $token
 * @var string $name
 * @var string $username
 */
use App\Core\View;
$min = max(8, \App\Services\SettingsService::int('security.password_min_length', 10));
?>
<h1 class="mb-2 text-xl font-bold text-slate-900">Set a new password</h1>
<p class="mb-4 text-sm text-slate-500">For <strong class="text-slate-800"><?= e($name) ?></strong> (<?= e($username) ?>). This link works once.</p>
<?= View::partial('partials/password_errors') ?>
<form method="post" action="<?= e(route('password.reset.update', ['token' => $token])) ?>" novalidate>
    <?= csrf_field() ?>
    <?= View::component('form_field', ['name' => 'password', 'label' => 'New password', 'type' => 'password', 'error' => '',
        'help' => "At least {$min} characters, with letters and numbers. Avoid your name and common passwords.",
        'attrs' => ['autocomplete' => 'new-password', 'minlength' => $min, 'maxlength' => 72, 'autofocus' => 'autofocus']]) ?>
    <?= View::component('form_field', ['name' => 'password_confirmation', 'label' => 'Repeat new password', 'type' => 'password',
        'attrs' => ['autocomplete' => 'new-password', 'maxlength' => 72]]) ?>
    <button type="submit" class="btn btn-primary w-full">Save new password</button>
</form>
