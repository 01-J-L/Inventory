<?php
/**
 * @var bool $forced
 * @var int $minLength
 */
use App\Core\View;
?>
<div class="mb-4"><?= View::component('back_button', ['label' => 'Back to My account', 'fallbackRoute' => 'account']) ?></div>
<div class="max-w-xl">
    <div class="card">
        <div class="card-body">
            <?php if ($forced): ?>
                <div class="alert alert-warning mb-4">You signed in with a one-time password. Choose your own password to continue.</div>
            <?php endif; ?>
            <?= View::partial('partials/password_errors') ?>
            <form method="post" action="<?= e(route('account.password.update')) ?>" novalidate>
                <?= csrf_field() ?>
                <?= View::component('form_field', ['name' => 'current_password', 'label' => 'Current password', 'type' => 'password', 'required' => true,
                    'attrs' => ['autocomplete' => 'current-password', 'autofocus' => 'autofocus']]) ?>
                <?= View::component('form_field', ['name' => 'password', 'label' => 'New password', 'type' => 'password', 'required' => true,
                    'help' => "At least {$minLength} characters, with letters and numbers. Avoid your name and common passwords.", 'error' => '',
                    'attrs' => ['autocomplete' => 'new-password', 'minlength' => $minLength, 'maxlength' => 72]]) ?>
                <?= View::component('form_field', ['name' => 'password_confirmation', 'label' => 'Repeat new password', 'type' => 'password', 'required' => true,
                    'attrs' => ['autocomplete' => 'new-password', 'maxlength' => 72]]) ?>
                <div class="flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-primary">Save new password</button>
                    <?php if (!$forced): ?><a class="btn btn-secondary" href="<?= e(route('account')) ?>">Cancel</a><?php endif; ?>
                </div>
            </form>
            <p class="mt-4 text-xs text-slate-500">Changing your password signs you out of every other device.</p>
        </div>
    </div>
</div>
