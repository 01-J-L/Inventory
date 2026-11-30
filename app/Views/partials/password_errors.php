<?php
/** Lists flashed password problems (from PasswordPolicy and the services). */
$errors = \App\Core\Session::getFlash('errors', []);
$list = is_array($errors) && isset($errors['password']) && is_array($errors['password']) ? $errors['password'] : [];
if ($list !== []): ?>
<div class="alert alert-danger mb-4" role="alert">
    <div>
        <p class="font-semibold">The password was not changed:</p>
        <ul class="mt-1 list-inside list-disc text-sm">
            <?php foreach ($list as $msg): ?><li><?= e($msg) ?></li><?php endforeach; ?>
        </ul>
    </div>
</div>
<?php endif; ?>
