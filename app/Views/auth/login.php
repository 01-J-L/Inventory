<?php
/**
 * Sign-in form, shared by /login (staff), /ownerlogin and /adminlogin.
 *
 * @var string $next
 * @var string $portal staff | owner | admin
 * @var array<string, array{label: string, route: string, home: string, roles: list<string>}> $portals
 */
use App\Core\View;

$portal ??= 'staff';
$portals ??= [];
$current = $portals[$portal] ?? ['label' => 'Sign in', 'route' => 'login'];
$subtitle = match ($portal) {
    'owner' => 'For the business Owner only.',
    'admin' => 'For system Administrators only.',
    default => 'For Warehouse and Finance staff.',
};
?>
<h1 class="text-xl font-bold text-slate-900"><?= e($current['label']) ?></h1>
<p class="mb-4 mt-1 text-sm text-slate-500"><?= e($subtitle) ?></p>
<form method="post" action="<?= e(route($current['route'] . '.attempt')) ?>" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">
    <?= View::component('form_field', ['name' => 'identifier', 'label' => 'Username or email',
        'attrs' => ['autocomplete' => 'username', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'maxlength' => 190, 'autofocus' => 'autofocus']]) ?>
    <?= View::component('form_field', ['name' => 'password', 'label' => 'Password', 'type' => 'password',
        'attrs' => ['autocomplete' => 'current-password', 'maxlength' => 4096]]) ?>
    <button type="submit" class="btn btn-primary w-full py-2.5">Sign in</button>
</form>
<p class="mt-4 text-center text-sm"><a class="font-semibold text-brand-700 hover:underline" href="<?= e(route('password.forgot')) ?>">Forgot your password?</a></p>
<?php $others = array_filter($portals, static fn ($code) => $code !== $portal, ARRAY_FILTER_USE_KEY); ?>
<?php if ($others !== []): ?>
<p class="mt-3 text-center text-xs text-slate-500">
    <?php $links = []; foreach ($others as $p) { $links[] = '<a class="hover:underline" href="' . e(route($p['route'])) . '">' . e($p['label']) . '</a>'; } ?>
    <?= implode(' · ', $links) ?>
</p>
<?php endif; ?>
