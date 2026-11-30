<?php

declare(strict_types=1);

/*
 * Framework-free test runner.
 *
 *   php tests/run.php              all tests
 *   php tests/run.php Router       only test classes whose name contains "Router"
 *
 * Test files: tests/Unit/*Test.php and tests/Integration/*Test.php.
 * Each defines a class extending Tests\TestCase with public test*() methods.
 * DatabaseTest uses the database in .env and
 * only creates TEMPORARY tables. SchemaTest rebuilds a separate database
 * named in DB_TEST_DATABASE (default "<DB_DATABASE>_test", must end in _test).
 * Exit code 0 = all passed, 1 = failures.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run the tests from the command line.');
}

require dirname(__DIR__) . '/app/bootstrap.php';
require __DIR__ . '/TestCase.php';
require __DIR__ . '/TestDatabase.php';

App\Core\App::boot();

// Tests run the error handler's warning->exception conversion, but their
// failures are reported by the runner, not rendered as pages.
restore_exception_handler();


$filter = $argv[1] ?? '';
$files = array_merge(glob(__DIR__ . '/Unit/*Test.php') ?: [], glob(__DIR__ . '/Integration/*Test.php') ?: []);

$passed = $failed = $skipped = 0;
$failures = [];
$start = microtime(true);

foreach ($files as $file) {
    $class = 'Tests\\' . basename(dirname($file)) . '\\' . basename($file, '.php');
    if ($filter !== '' && stripos($class, $filter) === false) {
        continue;
    }
    require_once $file;

    $methods = array_filter(get_class_methods($class), static fn ($m) => str_starts_with($m, 'test'));
    echo PHP_EOL . $class . PHP_EOL;

    foreach ($methods as $method) {
        /** @var Tests\TestCase $test */
        $test = new $class();
        try {
            $test->setUp();
            $test->{$method}();
            $test->tearDown();
            echo "  \u{2713} {$method}" . PHP_EOL;
            $passed++;
        } catch (Tests\SkippedTest $s) {
            echo "  - {$method} (skipped: {$s->getMessage()})" . PHP_EOL;
            $skipped++;
        } catch (Throwable $e) {
            try {
                $test->tearDown();
            } catch (Throwable) {
            }
            echo "  \u{2717} {$method}" . PHP_EOL;
            $failures[] = "{$class}::{$method}\n    " . get_class($e) . ': ' . $e->getMessage()
                . "\n    at " . $e->getFile() . ':' . $e->getLine();
            $failed++;
        }
    }
}

echo PHP_EOL . str_repeat('=', 60) . PHP_EOL;
foreach ($failures as $f) {
    echo "FAILED {$f}" . PHP_EOL . PHP_EOL;
}
printf("%d passed, %d failed, %d skipped in %.2fs%s", $passed, $failed, $skipped, microtime(true) - $start, PHP_EOL);
exit($failed === 0 ? 0 : 1);
