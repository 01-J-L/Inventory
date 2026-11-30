<?php
/**
 * Bare layout for error pages: no navigation and nothing that needs the
 * database, so it still renders when something earlier in the request failed.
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
    <title><?= e($title ?? 'Error') ?> · <?= e($appName) ?></title>
    <link rel="icon" href="<?= e($logo) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="min-h-full bg-slate-100">
<main class="grid min-h-screen place-items-center px-4 py-10">
    <div class="w-full max-w-lg">
        <div class="mb-6 flex flex-col items-center text-center">
            <img src="<?= e($logo) ?>" alt="<?= e($appName) ?>" class="h-20 w-20 rounded-2xl bg-white object-contain shadow-sm ring-1 ring-slate-200">
            <p class="mt-3 text-lg font-bold tracking-tight text-slate-900"><?= e($appName) ?></p>
        </div>
        <?= $content ?>
    </div>
</main>
</body>
</html>
