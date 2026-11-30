<?php

declare(strict_types=1);

/*
 * Overselling race test: several processes sell the same product at the same
 * moment, asking for more units in total than are in stock.
 *
 *   php tests/concurrency/sale_race.php        (4 workers × 30 sales of 1 unit, 50 in stock)
 *
 * Runs against the TEST database (name must end in _test).
 * Expected: exactly 50 sold, stock 0 (never negative), every refused sale
 * refused cleanly, and stock = ledger.
 */

require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Exceptions\ValidationException;
use App\Services\AuditService;
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Services\SaleService;
use App\Services\SettingsService;

App::boot();
restore_exception_handler();

$name = (string) (env('DB_TEST_DATABASE') ?: Config::get('database.database') . '_test');
if (!str_ends_with($name, '_test')) {
    fwrite(STDERR, "Refused: test database name must end in _test ({$name}).\n");
    exit(1);
}
$db = new Database(['database' => $name] + (array) Config::get('database'));
AuditService::useDatabase($db);
SettingsService::useDatabase($db);

if (($argv[1] ?? '') === '--worker') {
    [, , $pid, $actor, $count, $account] = $argv;
    $svc = new SaleService($db);
    $price = (string) $db->fetchValue('SELECT selling_price FROM products WHERE id = ?', [(int) $pid]);
    $out = ['sold' => 0, 'refused' => 0, 'errors' => 0];
    for ($i = 0; $i < (int) $count; $i++) {
        try {
            $svc->checkout(['idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'walk_in', 'payment_method' => 'cash',
                'financial_account_id' => $account, 'items' => [['product_id' => $pid, 'qty' => '1', 'expected_price' => $price]]], (int) $actor);
            $out['sold']++;
        } catch (ValidationException | DomainException $e) {
            $out['refused']++;   // "Only 0 in stock" / "Not enough stock": the correct answer once sold out
        } catch (Throwable $e) {
            $out['errors']++;
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
        }
    }
    echo json_encode($out);
    exit(0);
}

$workers = 4;
$each = 30;
$stockStart = 50;
$actor = (int) ($db->fetchValue("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.code IN ('owner','admin') ORDER BY u.id LIMIT 1") ?: 0);
if ($actor === 0) {
    $actor = $db->insert('users', ['role_id' => (int) $db->fetchValue("SELECT id FROM roles WHERE code = 'owner'"), 'username' => 'race_' . bin2hex(random_bytes(3)),
        'email' => 'race_' . bin2hex(random_bytes(3)) . '@example.test', 'full_name' => 'Race Test', 'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT)]);
}
$account = (int) ($db->fetchValue('SELECT id FROM financial_accounts WHERE is_active = 1 ORDER BY id LIMIT 1') ?: 0);
if ($account === 0) {
    $account = $db->insert('financial_accounts', ['name' => 'Race Till ' . bin2hex(random_bytes(2)), 'account_type' => 'cash']);
}
$pid = (new ProductService($db))->create(['name' => 'Race Sale ' . bin2hex(random_bytes(3)), 'unit' => 'piece', 'cost_price' => '10.00',
    'selling_price' => '25.00', 'reorder_level' => '1', 'status' => 'active'], $actor);
(new InventoryService($db))->adjust(['product_id' => (string) $pid, 'type' => 'opening', 'qty' => (string) $stockStart, 'unit_cost' => '10', 'reason' => 'Race test'], $actor);

$procs = [];
$pipes = [];
for ($w = 0; $w < $workers; $w++) {
    $procs[] = proc_open([PHP_BINARY, __FILE__, '--worker', (string) $pid, (string) $actor, (string) $each, (string) $account],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$w]);
}
$totals = ['sold' => 0, 'refused' => 0, 'errors' => 0];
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
$ledger = (int) $db->fetchValue('SELECT SUM(qty_change) FROM inventory_movements WHERE product_id = ?', [$pid]);
$orders = (int) $db->fetchValue('SELECT COUNT(DISTINCT i.sales_order_id) FROM sales_order_items i WHERE i.product_id = ?', [$pid]);
$numbers = $db->fetch('SELECT COUNT(*) AS n, COUNT(DISTINCT o.order_number) AS u FROM sales_orders o JOIN sales_order_items i ON i.sales_order_id = o.id WHERE i.product_id = ?', [$pid]);

$checks = [
    "exactly {$stockStart} sold ({$totals['sold']})" => $totals['sold'] === $stockStart,
    "the rest refused cleanly ({$totals['refused']} of " . ($workers * $each - $stockStart) . ')' => $totals['refused'] === $workers * $each - $stockStart,
    "no unexpected errors ({$totals['errors']})" => $totals['errors'] === 0,
    "stock is 0, never negative ({$stock})" => $stock === 0,
    "stock equals the ledger ({$ledger})" => $stock === $ledger,
    "one order per sale ({$orders})" => $orders === $stockStart,
    "order numbers unique ({$numbers['u']} of {$numbers['n']})" => (int) $numbers['u'] === (int) $numbers['n'],
];
$fail = 0;
foreach ($checks as $label => $ok) {
    echo ($ok ? "  \u{2713} " : "  \u{2717} ") . $label . "\n";
    $fail += $ok ? 0 : 1;
}
echo $fail === 0 ? "Race test passed\n" : "Race test FAILED\n";
exit($fail === 0 ? 0 : 1);
