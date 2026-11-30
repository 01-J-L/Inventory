<?php

declare(strict_types=1);

/*
 * Command-line system check (same checks as the /health page).
 *
 *   php bin/check.php
 *
 * Exit code 0 = ready, 1 = at least one check failed.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

App\Core\App::boot();

$result = (new App\Services\HealthCheckService())->run();

$symbols = ['pass' => '[ OK ]', 'warn' => '[WARN]', 'fail' => '[FAIL]'];
$group = null;
foreach ($result['checks'] as $c) {
    if ($c['group'] !== $group) {
        $group = $c['group'];
        echo PHP_EOL . $group . PHP_EOL . str_repeat('-', strlen($group)) . PHP_EOL;
    }
    printf("%s %-42s %s%s", $symbols[$c['status']] ?? $c['status'], $c['name'], $c['detail'], PHP_EOL);
}

echo PHP_EOL . ($result['ready'] ? 'READY: PHP is connected to MySQL.' : 'NOT READY: fix the [FAIL] lines above.') . PHP_EOL;
exit($result['ready'] ? 0 : 1);
