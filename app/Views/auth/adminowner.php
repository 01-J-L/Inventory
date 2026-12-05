<?php
/**
 * Admin & Owner sign-in portal (/adminowner). Same AuthService as /login;
 * the server accepts only Admin and Owner accounts here.
 *
 * @var string $next
 */
use App\Core\View;
?>
<div class="portal-head">
    <span class="portal-badge"><?= icon('shield') ?>Admin &amp; Owner portal</span>
    <h1 class="mt-3 text-xl font-bold text-slate-900">Sign in to manage Naturganic</h1>
    <p class="mt-1 text-sm text-slate-500">For Administrator and Owner accounts. Your access covers both workspaces, MAIN and KMB.</p>
</div>
<form method="post" action="<?= e(route('adminowner.attempt')) ?>" novalidate class="mt-6">
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">
    <?= View::component('form_field', ['name' => 'identifier', 'label' => 'Username or email',
        'attrs' => ['autocomplete' => 'username', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'maxlength' => 190, 'autofocus' => 'autofocus']]) ?>
    <?= View::component('form_field', ['name' => 'password', 'label' => 'Password', 'type' => 'password',
        'attrs' => ['autocomplete' => 'current-password', 'maxlength' => 4096]]) ?>
    <button type="submit" class="btn btn-primary w-full py-2.5">Sign in securely</button>
</form>
<div class="mt-5 flex flex-col items-center gap-2 text-center text-sm">
    <a class="font-semibold text-brand-700 hover:underline" href="<?= e(route('password.forgot')) ?>">Forgot your password?</a>
    <a class="text-slate-500 hover:text-slate-800 hover:underline" href="<?= e(route('login')) ?>">Warehouse or Finance? Staff sign-in</a>
</div>
<p class="portal-note"><?= icon('clock') ?>Repeated wrong passwords lock the account for a while. Every sign-in is recorded in the audit trail.</p>
