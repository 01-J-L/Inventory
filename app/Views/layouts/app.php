<?php
/**
 * Main application layout (Tailwind CSS).
 *
 *  - sidebar: permanent on large screens, slide-in panel below 1024px;
 *    lists only the modules this role may open (config/navigation.php);
 *  - top bar: brand logo, mobile menu button, user menu;
 *  - one-time messages appear as toasts; one shared confirmation dialog.
 *
 * Variables: $content (page HTML), $title, optional $pageActions (trusted HTML).
 *
 * @var string $content
 * @var string|null $title
 * @var string|null $subtitle
 * @var string|null $pageActions
 */
$appName = (string) config('app.name');
$user = currentUser();
$currentPath = \App\Core\App::request()?->path() ?? '/';
$nav = $user !== null ? navigation($currentPath) : [];
$logo = logo_url();
$initial = $user !== null ? mb_strtoupper(mb_substr((string) $user['full_name'], 0, 1)) : '';
// MAIN / KMB: Owner and Admin get the switcher; staff see which business they work in.
$businessDb = \App\Core\Auth::service()->database();
$businesses = $user !== null ? \App\Core\Business::all($businessDb) : [];
$activeBusiness = \App\Core\Business::info(\App\Core\Business::id(), $businessDb);
$canSwitch = \App\Core\Business::canSwitch($user);
?>
<!doctype html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="currency-symbol" content="<?= e(currency_symbol()) ?>">
    <title><?= e(($title ?? '') !== '' ? $title . ' · ' . $appName : $appName) ?></title>
    <link rel="icon" href="<?= e($logo) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/extra.css')) ?>">
</head>
<body class="min-h-full bg-slate-50">
<a class="skip-link" href="#main">Skip to content</a>

<header class="app-topbar">
    <div class="mx-auto flex w-full max-w-[1600px] items-center gap-2 px-4 sm:px-6">
        <?php if ($user !== null): ?>
        <button type="button" class="btn-icon lg:hidden" data-sidebar-toggle aria-controls="sidebar"
                aria-expanded="false" aria-label="Open menu"><?= icon('menu') ?></button>
        <?php endif; ?>
        <a class="app-brand min-w-0" href="<?= e(url('/')) ?>">
            <span class="app-brand-mark"><img src="<?= e($logo) ?>" alt=""></span>
            <span class="truncate"><?= e($appName) ?></span>
        </a>
        <?php if ($user !== null && $businesses !== []): ?>
            <?php if ($canSwitch): ?>
            <div class="relative ml-1 shrink-0" data-dropdown>
                <button type="button" class="business-switch" data-dropdown-toggle aria-expanded="false" aria-haspopup="true"
                        aria-label="Active business: <?= e($activeBusiness['code'] ?? 'MAIN') ?>. Change business">
                    <span class="business-dot" aria-hidden="true"></span>
                    <span><?= e($activeBusiness['code'] ?? 'MAIN') ?></span>
                    <span class="text-slate-400"><?= icon('chevron-down') ?></span>
                </button>
                <div class="dropdown-menu business-menu" data-dropdown-menu hidden>
                    <div class="px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Business</div>
                    <?php foreach ($businesses as $b): if ($b['is_active'] !== 1) { continue; } $isActive = $b['id'] === ($activeBusiness['id'] ?? 0); ?>
                    <form method="post" action="<?= e(route('business.switch')) ?>" class="m-0">
                        <?= csrf_field() ?>
                        <input type="hidden" name="business_id" value="<?= e((string) $b['id']) ?>">
                        <button type="submit" class="dropdown-item<?= $isActive ? ' font-semibold text-brand-700' : '' ?>" <?= $isActive ? 'aria-current="true"' : '' ?>>
                            <?= $isActive ? icon('check') : '<span class="inline-block w-4"></span>' ?>
                            <span><?= e($b['code']) ?></span>
                            <span class="ml-auto truncate text-xs text-slate-500"><?= e($b['name']) ?></span>
                        </button>
                    </form>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php else: ?>
            <span class="business-badge ml-1 shrink-0" title="You work in <?= e($activeBusiness['name'] ?? 'MAIN') ?>"><?= e($activeBusiness['code'] ?? 'MAIN') ?></span>
            <?php endif; ?>
        <?php endif; ?>
        <span class="mr-auto"></span>
        <?php if ($user !== null): ?>
        <div class="relative" data-dropdown>
            <button type="button" class="flex cursor-pointer items-center gap-2 rounded-xl px-1.5 py-1.5 text-left transition-colors hover:bg-slate-100"
                    data-dropdown-toggle aria-expanded="false" aria-haspopup="true">
                <span class="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-brand-700 text-sm font-bold text-white" aria-hidden="true"><?= e($initial) ?></span>
                <span class="hidden min-w-0 md:block">
                    <span class="block truncate text-sm font-semibold text-slate-900"><?= e($user['full_name']) ?></span>
                    <span class="block truncate text-xs text-slate-500"><?= e($user['role_name']) ?></span>
                </span>
                <span class="hidden text-slate-400 md:block"><?= icon('chevron-down') ?></span>
            </button>
            <div class="dropdown-menu" id="user-menu" data-dropdown-menu hidden>
                <div class="px-3 py-2 md:hidden">
                    <p class="truncate text-sm font-semibold text-slate-900"><?= e($user['full_name']) ?></p>
                    <p class="truncate text-xs text-slate-500"><?= e($user['role_name']) ?></p>
                </div>
                <a class="dropdown-item" href="<?= e(route('account')) ?>"><?= icon('user') ?>My account</a>
                <a class="dropdown-item" href="<?= e(route('account.activity')) ?>"><?= icon('clock') ?>Sign-in activity</a>
                <a class="dropdown-item" href="<?= e(route('account.password')) ?>"><?= icon('shield') ?>Change password</a>
                <div class="dropdown-divider"></div>
                <form method="post" action="<?= e(route('logout')) ?>" class="m-0">
                    <?= csrf_field() ?>
                    <button type="submit" class="dropdown-item text-red-600 hover:bg-red-50"><?= icon('logout') ?>Sign out</button>
                </form>
            </div>
        </div>
        <?php else: ?>
        <a class="btn btn-secondary btn-sm" href="<?= e(route('login')) ?>">Sign in</a>
        <?php endif; ?>
    </div>
</header>

<div class="app-shell">
    <?php if ($user !== null): ?>
    <div class="app-sidebar-backdrop" id="sidebar-backdrop" data-sidebar-close hidden></div>
    <aside class="app-sidebar" id="sidebar" aria-label="Main navigation">
        <div class="flex items-center justify-between px-3 pb-3 lg:hidden">
            <span class="text-sm font-bold text-slate-900">Menu</span>
            <button type="button" class="btn-icon" data-sidebar-close aria-label="Close menu"><?= icon('x') ?></button>
        </div>
        <nav class="flex flex-col">
            <?php foreach ($nav as $section): ?>
                <?php if ($section['heading'] !== null): ?>
                    <div class="nav-heading"><?= e($section['heading']) ?></div>
                <?php endif; ?>
                <ul class="space-y-0.5">
                    <?php foreach ($section['items'] as $item): ?>
                    <li>
                        <a class="nav-link<?= $item['active'] ? ' active' : '' ?>" href="<?= e($item['url']) ?>"
                           <?= $item['active'] ? 'aria-current="page"' : '' ?>>
                            <?= icon($item['icon']) ?><span class="truncate"><?= e($item['label']) ?></span>
                        </a>
                    </li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
        </nav>
    </aside>
    <?php endif; ?>

    <main class="app-main" id="main" tabindex="-1">
        <?php if (($title ?? '') !== '' || !empty($pageActions)): ?>
        <div class="page-header">
            <div>
                <h1 class="page-title"><?= e($title ?? '') ?></h1>
                <?php if (($subtitle ?? '') !== ''): ?><p class="page-subtitle"><?= e($subtitle) ?></p><?php endif; ?>
            </div>
            <?php if (!empty($pageActions)): ?><div class="flex flex-wrap items-center gap-2"><?= $pageActions ?></div><?php endif; ?>
        </div>
        <?php endif; ?>
        <?= $content ?>
        <footer class="app-footer">
            &copy; <?= e(now_local()->format('Y')) ?> <?= e(company_name()) ?> · Times shown in <?= e(config('app.timezone')) ?> · Amounts in <?= e(currency_code()) ?> (<?= e(currency_symbol()) ?>)
        </footer>
    </main>
</div>

<?= \App\Core\View::partial('partials/toasts') ?>
<?= \App\Core\View::partial('partials/confirm_modal') ?>

<?php if (!empty($useCharts)): ?>
<script src="<?= e(asset('vendor/chartjs-4.6.2/chart.umd.min.js')) ?>"></script>
<?php endif; ?>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<?php foreach ((array) ($pageScripts ?? []) as $script): ?>
<script src="<?= e(asset('js/' . basename((string) $script))) ?>"></script>
<?php endforeach; ?>
</body>
</html>
