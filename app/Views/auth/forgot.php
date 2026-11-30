<?php use App\Core\View; ?>
<h1 class="mb-2 text-xl font-bold text-slate-900">Forgot your password?</h1>
<p class="mb-4 text-sm text-slate-500">Enter your username or email. Your Administrator will be notified and will give you a
    one-time link to set a new password.</p>
<form method="post" action="<?= e(route('password.forgot.send')) ?>" novalidate>
    <?= csrf_field() ?>
    <?= View::component('form_field', ['name' => 'identifier', 'label' => 'Username or email',
        'attrs' => ['autocomplete' => 'username', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'maxlength' => 190, 'autofocus' => 'autofocus']]) ?>
    <button type="submit" class="btn btn-primary w-full">Send request</button>
</form>
<p class="mt-4 text-center text-sm"><a class="font-semibold text-brand-700 hover:underline" href="<?= e(route('login')) ?>">Back to sign in</a></p>
