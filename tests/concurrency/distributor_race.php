<?php

declare(strict_types=1);

/*
 * Race test for distributor downstream sales (0011): several processes sell
 * from the SAME distributor's stock at the same moment, and every fourth
 * submission reuses ONE shared form key (a double-click hitting different PHP
 * processes). The distributor holds 30 units; 45 distinct sales are attempted.
 *
 *   php tests/concurrency/distributor_race.php        (4 workers × 15)
 *
 * Runs against the TEST database (DB_TEST_DATABASE, must end in _test).
 * Expected: exactly 30 units sold and never more, distributor stock 0 and
 * equal to its ledger, unique DS numbers, the shared key saved at most once,
 * and Naturganic's own stock untouched by the race.
 */

require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Services\AuditService;
use App\Services\DistributorSaleService;
use App\Services\DistributorService;
use App\Services\FinanceService;
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Services\SaleService;
use App\Services\SettingsService;

App::boot();
// Every worker works in Naturganic (0013), as a signed-in Naturganic user would.
\App\Support\BusinessContext::set(['id' => 1, 'code' => 'MAIN', 'name' => 'Main', 'number_prefix' => null, 'theme' => 'green']);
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
    [, , $did, $pid, $actor, $count, $shared] = $argv;
    $svc = new DistributorSaleService($db);
    $out = ['saved' => 0, 'dupes' => 0, 'refused' => 0, 'errors' => 0];
    for ($i = 0; $i < (int) $count; $i++) {
        try {
            $r = $svc->record(['idempotency_key' => $i % 4 === 0 ? $shared : SaleService::newFormKey(), 'distributor_id' => $did, 'seller_name' => 'Race seller',
                'items' => [['product_id' => $pid, 'qty' => '1', 'unit_price' => '150.00']], 'amount_paid' => '', 'payment_method' => 'cash'], (int) $actor);
            $out[$r['duplicate'] ? 'dupes' : 'saved']++;
        } catch (\App\Exceptions\ValidationException | DomainException $e) {
            $out['refused']++;     // not enough distributor stock: the expected refusal
        } catch (Throwable $e) {
            $out['errors']++;
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
        }
    }
    echo json_encode($out);
    exit(0);
}

$workers = 4;
$each = 15;
$sfx = bin2hex(random_bytes(3));
$actor = $db->insert('users', ['business_id' => 1, 'role_id' => (int) $db->fetchValue("SELECT id FROM roles WHERE code = 'owner'"), 'username' => 'drace_' . $sfx,
    'email' => 'drace_' . $sfx . '@example.test', 'full_name' => 'Race Test', 'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT)]);
$pid = (new ProductService($db))->create(['name' => 'Race Tea ' . $sfx, 'unit' => 'pack', 'cost_price' => '100.00', 'selling_price' => '150.00', 'reorder_level' => '1', 'status' => 'active'], $actor);
(new InventoryService($db))->adjust(['product_id' => (string) $pid, 'type' => 'opening', 'qty' => '100', 'unit_cost' => '100', 'reason' => 'Race opening'], $actor);
$did = (new DistributorService($db))->create(['name' => 'Race Distributor ' . $sfx, 'distributor_type' => 'distributor', 'credit_allowed' => '1'], $actor);
$cash = (new FinanceService($db))->createAccount(['name' => 'Race Till ' . $sfx, 'account_type' => 'cash'], $actor);
(new SaleService($db))->checkout(['idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'distributor', 'distributor_id' => (string) $did, 'amount_paid' => '0',
    'payment_method' => 'cash', 'financial_account_id' => (string) $cash, 'items' => [['product_id' => (string) $pid, 'qty' => '30', 'expected_price' => '150.00']]], $actor);
$naturganicStock = (int) $db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$pid]);
$shared = SaleService::newFormKey();

$procs = [];
$pipes = [];
for ($w = 0; $w < $workers; $w++) {
    $procs[] = proc_open([PHP_BINARY, __FILE__, '--worker', (string) $did, (string) $pid, (string) $actor, (string) $each, $shared], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$w]);
}
$t = ['saved' => 0, 'dupes' => 0, 'refused' => 0, 'errors' => 0];
foreach ($procs as $w => $proc) {
    $res = json_decode((string) stream_get_contents($pipes[$w][1]), true) ?: [];
    $err = stream_get_contents($pipes[$w][2]);
    proc_close($proc);
    foreach ($t as $k => $_) {
        $t[$k] += (int) ($res[$k] ?? 0);
    }
    if ($err !== '') {
        fwrite(STDERR, $err);
    }
}

$held = (int) $db->fetchValue('SELECT qty FROM distributor_inventory WHERE distributor_id = ? AND product_id = ?', [$did, $pid]);
$ledger = (int) $db->fetchValue('SELECT COALESCE(SUM(qty_change), 0) FROM distributor_inventory_movements WHERE distributor_id = ? AND product_id = ?', [$did, $pid]);
$sold = (int) $db->fetchValue("SELECT COALESCE(SUM(i.qty), 0) FROM distributor_sale_items i JOIN distributor_sales s ON s.id = i.distributor_sale_id WHERE s.distributor_id = ? AND s.status = 'completed'", [$did]);
$numbers = (int) $db->fetchValue('SELECT COUNT(*) FROM distributor_sales WHERE distributor_id = ?', [$did]);
$distinct = (int) $db->fetchValue('SELECT COUNT(DISTINCT sale_number) FROM distributor_sales WHERE distributor_id = ?', [$did]);
$sharedSaved = (int) $db->fetchValue('SELECT COUNT(*) FROM distributor_sales WHERE idempotency_key = ?', [$shared]);

$checks = [
    'exactly 30 units sold, never more' => $sold === 30 && $t['saved'] === 30,
    'distributor stock is 0 and equals its ledger' => $held === 0 && $ledger === 0,
    'every DS number unique' => $numbers === $distinct && $numbers === $t['saved'],
    'shared form key saved at most once' => $sharedSaved <= 1,
    'all attempts accounted for (saved + duplicates + refused)' => $t['saved'] + $t['dupes'] + $t['refused'] === $workers * $each && $t['errors'] === 0,
    'Naturganic stock untouched by the race' => (int) $db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$pid]) === $naturganicStock,
];
printf("%d workers × %d: saved %d, duplicates %d, refused (no stock) %d, errors %d\n", $workers, $each, $t['saved'], $t['dupes'], $t['refused'], $t['errors']);
$ok = true;
foreach ($checks as $label => $pass) {
    echo ($pass ? "  \u{2713} " : "  \u{2717} ") . $label . "\n";
    $ok = $ok && $pass;
}
exit($ok ? 0 : 1);
