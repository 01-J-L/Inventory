<?php

declare(strict_types=1);

/*
 * Race test for stock-in: several processes record purchases of the same
 * product at the same moment, and every third submission reuses ONE shared
 * form key (a double-click hitting different PHP processes).
 *
 *   php tests/concurrency/purchase_race.php            (3 workers × 60)
 *
 * Runs against the TEST database (DB_TEST_DATABASE, must end in _test).
 * Expected: unique PO numbers, the shared key saved exactly once, and stock
 * equal to the number of purchases saved.
 */

require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Services\AuditService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\SupplierService;

App::boot();
restore_exception_handler();

$name = (string) (env('DB_TEST_DATABASE') ?: Config::get('database.database') . '_test');
if (!str_ends_with($name, '_test')) {
    fwrite(STDERR, "Refused: test database name must end in _test ({$name}).\n");
    exit(1);
}
$db = new Database(['database' => $name] + (array) Config::get('database'));
AuditService::useDatabase($db);

if (($argv[1] ?? '') === '--worker') {
    [, , $pid, $sid, $actor, $count, $shared] = $argv;
    $svc = new PurchaseService($db);
    $out = ['saved' => 0, 'dupes' => 0, 'errors' => 0];
    for ($i = 0; $i < (int) $count; $i++) {
        $input = ['supplier_id' => $sid, 'purchase_date' => $svc->today(),
            'idempotency_key' => $i % 3 === 0 ? $shared : PurchaseService::newFormKey(),
            'items' => [['product_id' => $pid, 'qty' => '1', 'unit_cost' => '10']]];
        try {
            $r = $svc->create($input, (int) $actor);
            $out[$r['duplicate'] ? 'dupes' : 'saved']++;
        } catch (Throwable $e) {
            $out['errors']++;
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
        }
    }
    echo json_encode($out);
    exit(0);
}

$workers = 3;
$each = 60;
$actor = (int) ($db->fetchValue("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.code IN ('owner','admin') ORDER BY u.id LIMIT 1") ?: 0);
if ($actor === 0) {
    $actor = $db->insert('users', ['role_id' => (int) $db->fetchValue("SELECT id FROM roles WHERE code = 'owner'"), 'username' => 'race_' . bin2hex(random_bytes(3)),
        'email' => 'race_' . bin2hex(random_bytes(3)) . '@example.test', 'full_name' => 'Race Test', 'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT)]);
}
$sid = (new SupplierService($db))->create(['name' => 'Race Supplier ' . bin2hex(random_bytes(3))], $actor);
$pid = (new ProductService($db))->create(['name' => 'Race Product ' . bin2hex(random_bytes(3)), 'reorder_level' => '1', 'status' => 'draft'], $actor);
$shared = PurchaseService::newFormKey();

$procs = [];
for ($w = 0; $w < $workers; $w++) {
    $cmd = [PHP_BINARY, __FILE__, '--worker', (string) $pid, (string) $sid, (string) $actor, (string) $each, $shared];
    $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$w]);
}
$totals = ['saved' => 0, 'dupes' => 0, 'errors' => 0];
foreach ($procs as $w => $proc) {
    $res = json_decode((string) stream_get_contents($pipes[$w][1]), true) ?: [];
    $err = stream_get_contents($pipes[$w][2]);
    proc_close($proc);
    foreach ($totals as $k => $_) {
        $totals[$k] += (int) ($res[$k] ?? 0);
    }
    if ($err) {
        fwrite(STDERR, $err);
    }
}
$stock = (int) $db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$pid]);
$row = $db->fetch('SELECT COUNT(*) AS n, COUNT(DISTINCT po_number) AS u FROM purchases WHERE supplier_id = ?', [$sid]);
$sharedCount = (int) $db->fetchValue('SELECT COUNT(*) FROM purchases WHERE idempotency_key = ?', [$shared]);
$ledger = (int) $db->fetchValue('SELECT COALESCE(SUM(qty_change), 0) FROM inventory_movements WHERE product_id = ?', [$pid]);
$expectedSaved = $workers * $each - $workers * (int) ceil($each / 3) + 1;

$checks = [
    "no errors ({$totals['errors']})" => $totals['errors'] === 0,
    "{$expectedSaved} purchases saved ({$row['n']})" => (int) $row['n'] === $expectedSaved,
    "every PO number unique ({$row['u']} distinct)" => (int) $row['u'] === (int) $row['n'],
    "shared form key saved once ({$sharedCount})" => $sharedCount === 1,
    "stock equals purchases ({$stock})" => $stock === (int) $row['n'],
    "stock equals the ledger ({$ledger})" => $stock === $ledger,
];
$fail = 0;
foreach ($checks as $label => $ok) {
    echo ($ok ? "  \u{2713} " : "  \u{2717} ") . $label . "\n";
    $fail += $ok ? 0 : 1;
}
echo $fail === 0 ? "Race test passed\n" : "Race test FAILED\n";
exit($fail === 0 ? 0 : 1);
