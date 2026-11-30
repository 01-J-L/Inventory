<?php /** @var string $next */
use App\Core\View;
?>
<h1 class="mb-4 text-xl font-bold text-slate-900">Sign in</h1>
<form method="post" action="<?= e(route('login.attempt')) ?>" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">
    <?= View::component('form_field', ['name' => 'identifier', 'label' => 'Username or email',
        'attrs' => ['autocomplete' => 'username', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'maxlength' => 190, 'autofocus' => 'autofocus']]) ?>
    <?= View::component('form_field', ['name' => 'password', 'label' => 'Password', 'type' => 'password',
        'attrs' => ['autocomplete' => 'current-password', 'maxlength' => 4096]]) ?>
    <button type="submit" class="btn btn-primary w-full py-2.5">Sign in</button>
</form>
<p class="mt-4 text-center text-sm"><a class="font-semibold text-brand-700 hover:underline" href="<?= e(route('password.forgot')) ?>">Forgot your password?</a></p>
