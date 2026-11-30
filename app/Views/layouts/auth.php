<?php
/**
 * Layout for sign-in pages: no navigation, one centred card (Tailwind CSS).
 *
 * @var string $content
 * @var string|null $title
 */
$appName = (string) config('app.name');
$logo = logo_url();
?>
<!doctype html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e(($title ?? '') !== '' ? $title . ' · ' . $appName : $appName) ?></title>
    <link rel="icon" href="<?= e($logo) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="min-h-full bg-slate-100">
<main class="grid min-h-screen place-items-center px-4 py-10">
    <div class="w-full max-w-md">
        <div class="mb-6 flex flex-col items-center text-center">
            <a href="<?= e(url('/')) ?>" class="block">
                <img src="<?= e($logo) ?>" alt="<?= e($appName) ?>" class="h-24 w-24 rounded-2xl object-contain shadow-sm ring-1 ring-slate-200 bg-white">
            </a>
            <p class="mt-4 text-xl font-bold tracking-tight text-slate-900"><?= e($appName) ?></p>
            <p class="mt-0.5 text-sm text-slate-500">Inventory management</p>
        </div>
        <div class="card">
            <div class="card-body p-6 sm:p-8">
                <?= \App\Core\View::partial('partials/flash') ?>
                <?= $content ?>
            </div>
        </div>
        <p class="mt-6 text-center text-xs text-slate-500">
            Secure sign-in · <?= e(config('app.timezone')) ?>
        </p>
    </div>
</main>
<script src="<?= e(asset('js/app.js')) ?>"></script>
</body>
</html>
