<?php

declare(strict_types=1);

/*
 * Data consistency check (Phase 14): every stored total agrees with the
 * records it summarises (stock vs ledger, orders vs lines and payments,
 * funds vs payments and expenses, reversals, audit entries). Read-only.
 *
 *   php bin/integrity.php
 *
 * Exit code 0 = consistent, 1 = at least one check found records that disagree.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

App\Core\App::boot();

try {
    // Every business at once (MAIN and KMB); the checks only read.
    App\Core\Business::unscoped();
    $checks = (new App\Services\IntegrityService(App\Core\Database::instance()))->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . App\Core\Database::safeMessage($e) . PHP_EOL);
    exit(1);
}
$group = null;
$bad = 0;
foreach ($checks as $c) {
    if ($c['group'] !== $group) {
        $group = $c['group'];
        echo PHP_EOL . $group . PHP_EOL . str_repeat('-', strlen($group)) . PHP_EOL;
    }
    printf("%s %s%s       %s%s", $c['ok'] ? '[ OK ]' : '[FAIL]', $c['label'], PHP_EOL, $c['detail'], PHP_EOL);
    $bad += $c['ok'] ? 0 : 1;
}
echo PHP_EOL . ($bad === 0 ? 'CONSISTENT: every check passed.' : "{$bad} check(s) found records that disagree. Do not edit tables by hand; report the record numbers.") . PHP_EOL;
exit($bad === 0 ? 0 : 1);
