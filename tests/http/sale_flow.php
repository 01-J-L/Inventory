<?php

declare(strict_types=1);

/*
 * End-to-end point-of-sale flow over real HTTP: sell, double submit,
 * insufficient stock, failed payments, changed price, credit sale, later
 * payment, receipt, void.
 *
 *   php tests/http/sale_flow.php http://localhost/naturganic-pos/public
 *
 * It WRITES sales, stock and payments, so it runs only when the database in
 * .env ends in "_qa" (a throwaway copy). See README §4.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run from the command line.');
}

require dirname(__DIR__, 2) . '/app/bootstrap.php';
require __DIR__ . '/Browser.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Services\AccountService;
use App\Services\InventoryService;
use App\Services\ProductService;

App::boot();
restore_exception_handler();

$base = rtrim($argv[1] ?? (string) Config::get('app.url'), '/');
$dbName = (string) Config::get('database.database', '');
if (Config::get('app.env') === 'production' || !str_ends_with($dbName, '_qa')) {
    fwrite(STDERR, "Refused: this script writes sales and payments. Point DB_DATABASE at a throwaway copy whose name ends in _qa (now: {$dbName}).\n");
    exit(1);
}

$passed = 0;
$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? "  \u{2713} " : "  \u{2717} ") . $name . (!$ok && $detail !== '' ? "  [{$detail}]" : '') . "\n";
};
$location = static fn (array $r): string => $r['headers']['location'][0] ?? '';
$follow = static function (Browser $b, array $r) use ($base): array {
    $to = $r['headers']['location'][0] ?? '';
    if ($to !== '' && !str_starts_with($to, 'http')) {
        $to = 'http://' . (parse_url($base, PHP_URL_HOST) ?: 'localhost') . $to;
    }
    return $b->get($to);
};
$formKey = static fn (array $page): string => preg_match('/name="idempotency_key" value="([0-9a-f]{64})"/', $page['body'], $m) ? $m[1] : '';

$db = Database::instance();
$sfx = bin2hex(random_bytes(3));
$password = 'Qa-Sale-2026-' . $sfx;
$users = [];
foreach (['finance', 'owner'] as $role) {
    $users[$role] = $db->insert('users', [
        'role_id' => (int) $db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
        'username' => "qas_{$role}_{$sfx}", 'email' => "qas_{$role}_{$sfx}@qa.invalid", 'full_name' => 'QA ' . ucfirst($role),
        'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 0,
    ]);
}
$ipSetting = $db->fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'security.ip_max_failures'");
$db->execute("UPDATE system_settings SET setting_value = '1000' WHERE setting_key = 'security.ip_max_failures'");

$ps = new ProductService($db);
$inv = new InventoryService($db);
$mk = static function (string $name, string $price, int $stock) use ($ps, $inv, $users): int {
    $id = $ps->create(['name' => $name, 'unit' => 'bottle', 'cost_price' => '100.00', 'selling_price' => $price, 'reorder_level' => '1', 'status' => 'active'], $users['owner']);
    $inv->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => (string) $stock, 'unit_cost' => '100', 'reason' => 'QA opening'], $users['owner']);
    return $id;
};
$a = $mk("QA Tea {$sfx}", '150.00', 10);
$b = $mk("QA Soap {$sfx}", '95.00', 2);
$cash = (int) ($db->fetchValue("SELECT id FROM financial_accounts WHERE is_active = 1 AND account_type = 'cash' ORDER BY id LIMIT 1") ?: 0);
$gcash = $db->insert('financial_accounts', ['name' => "QA GCash {$sfx}", 'account_type' => 'ewallet']);
$dist = $db->insert('distributors', ['name' => "QA Distributor {$sfx}", 'credit_allowed' => 1, 'created_by' => $users['owner']]);
$stock = static fn (int $id): int => (int) $db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$id]);
$sales = static fn (): int => (int) $db->fetchValue('SELECT COUNT(*) FROM sales_orders');

$sell = static function (Browser $br, array $items, array $extra = []) use ($formKey): array {
    $page = $br->get('/pos');
    $fields = $extra + [
        '_token' => Browser::token($page), 'idempotency_key' => $formKey($page),
        'customer_type' => 'walk_in', 'customer_name' => '', 'distributor_id' => '', 'order_discount' => '', 'amount_paid' => '',
        'payment_method' => 'cash', 'financial_account_id' => '', 'amount_tendered' => '', 'reference_no' => '', 'remarks' => '',
        'items' => $items,
    ];
    return [$br->post('/pos/checkout', $fields), $fields];
};

echo "Point-of-sale flow against {$base} (database {$dbName})\n";
try {
    $fin = new Browser($base);
    $fin->login("qas_finance_{$sfx}", $password);
    $own = new Browser($base);
    $own->login("qas_owner_{$sfx}", $password, '/', 'owner');

    echo "\nSelling\n";
    $pos = $fin->get('/pos')['body'];
    $check('POS lists the new products in its catalogue', str_contains($pos, "QA Tea {$sfx}") && str_contains($pos, "QA Soap {$sfx}"));
    [$r, $fields] = $sell($fin, [
        ['product_id' => (string) $a, 'qty' => '3', 'expected_price' => '150.00', 'discount' => ''],
        ['product_id' => (string) $b, 'qty' => '1', 'expected_price' => '95.00', 'discount' => '5'],
    ], ['financial_account_id' => (string) $cash, 'amount_tendered' => '1000', 'customer_name' => 'Ana']);
    $ok = $r['status'] === 302 && preg_match('#/sales/(\d+)\?done=1$#', $location($r), $m);
    $check('checkout redirects to the finished sale', (bool) $ok, $r['status'] . ' ' . $location($r));
    $saleId = (int) ($m[1] ?? 0);
    $done = $follow($fin, $r)['body'];
    $check('confirmation shows the total and the change (₱540.00, change ₱460.00)', str_contains($done, '₱540.00') && str_contains($done, 'Change ₱460.00'));
    $check('stock deducted: Tea 10 → 7, Soap 2 → 1', $stock($a) === 7 && $stock($b) === 1, $stock($a) . '/' . $stock($b));
    $row = $db->fetch('SELECT order_number, total, payment_status, created_by FROM sales_orders WHERE id = ?', [$saleId]) ?? [];
    $check('order saved with a unique number, paid, cashier recorded', preg_match('/^SO-\d{8}-\d{4}$/', (string) ($row['order_number'] ?? '')) === 1
        && ($row['payment_status'] ?? '') === 'paid' && (int) ($row['created_by'] ?? 0) === $users['finance'], json_encode($row));

    echo "\nDuplicate request\n";
    $r2 = $fin->post('/pos/checkout', $fields);
    $check('the same sale sent again opens the same order', str_contains($location($r2), "/sales/{$saleId}"), $location($r2));
    $check('...says it was already saved', str_contains($follow($fin, $r2)['body'], 'already saved'));
    $check('...and nothing was deducted twice', $stock($a) === 7 && $stock($b) === 1 && (int) $db->fetchValue('SELECT COUNT(*) FROM payments WHERE sales_order_id = ?', [$saleId]) === 1);

    echo "\nRefused sales (nothing saved)\n";
    $before = $sales();
    [$r] = $sell($fin, [['product_id' => (string) $b, 'qty' => '5', 'expected_price' => '95.00', 'discount' => '']], ['financial_account_id' => (string) $cash]);
    $back = $follow($fin, $r)['body'];
    $check('insufficient stock: back to the POS with "Only 1 … in stock"', str_contains($location($r), '/pos') && str_contains($back, 'Only 1') && str_contains($back, 'Nothing was saved'), $location($r));
    $check('...and the cart is restored', str_contains($back, '"oldItems":[{"product_id":"' . $b . '"'));
    [$r] = $sell($fin, [['product_id' => (string) $a, 'qty' => '1', 'expected_price' => '150.00', 'discount' => '']], ['financial_account_id' => (string) $cash, 'amount_tendered' => '100']);
    $check('failed payment: cash received less than the total', str_contains($follow($fin, $r)['body'], 'is less than the amount being paid'));
    [$r] = $sell($fin, [['product_id' => (string) $a, 'qty' => '1', 'expected_price' => '150.00', 'discount' => '']], ['payment_method' => 'gcash', 'financial_account_id' => (string) $gcash]);
    $check('failed payment: GCash without a reference number', str_contains($follow($fin, $r)['body'], 'GCash reference number'));
    [$r] = $sell($fin, [['product_id' => (string) $a, 'qty' => '1', 'expected_price' => '150.00', 'discount' => '']], ['financial_account_id' => (string) $cash, 'amount_paid' => '100']);
    $check('failed payment: walk-in paying only part', str_contains($follow($fin, $r)['body'], 'must be paid in full'));
    $db->execute("UPDATE products SET selling_price = '160.00' WHERE id = ?", [$a]);
    [$r] = $sell($fin, [['product_id' => (string) $a, 'qty' => '1', 'expected_price' => '150.00', 'discount' => '']], ['financial_account_id' => (string) $cash]);
    $check('price changed since the cart was built: refused', str_contains($follow($fin, $r)['body'], 'changed to ₱160.00'));
    $db->execute("UPDATE products SET selling_price = '150.00' WHERE id = ?", [$a]);
    $check('none of the refused attempts saved anything', $sales() === $before && $stock($a) === 7 && $stock($b) === 1);

    echo "\nCredit sale and later payment\n";
    [$r] = $sell($fin, [['product_id' => (string) $a, 'qty' => '2', 'expected_price' => '150.00', 'discount' => '']],
        ['customer_type' => 'distributor', 'distributor_id' => (string) $dist, 'amount_paid' => '100', 'payment_method' => 'gcash', 'financial_account_id' => (string) $gcash, 'reference_no' => 'GC-QA-1']);
    $credit = preg_match('#/sales/(\d+)#', $location($r), $m) ? (int) $m[1] : 0;
    $row = $db->fetch('SELECT amount_paid, balance_due, payment_status FROM sales_orders WHERE id = ?', [$credit]) ?? [];
    $check('distributor pays ₱100 of ₱300: partly paid, ₱200 due', ($row['payment_status'] ?? '') === 'partial' && ($row['balance_due'] ?? '') === '200.00', json_encode($row));
    $page = $fin->get("/sales/{$credit}");
    $r = $fin->post("/sales/{$credit}/payments", ['_token' => Browser::token($page), 'amount_paid' => '200', 'payment_method' => 'cash', 'financial_account_id' => (string) $cash, 'amount_tendered' => '', 'reference_no' => '']);
    $check('finance collects the ₱200 balance: paid', $db->fetchValue('SELECT payment_status FROM sales_orders WHERE id = ?', [$credit]) === 'paid');

    echo "\nReceipt\n";
    $rc = $fin->get("/sales/{$saleId}/receipt")['body'];
    $number = (string) $db->fetchValue('SELECT order_number FROM sales_orders WHERE id = ?', [$saleId]);
    $check('receipt shows number, items, total, cash and change', str_contains($rc, $number) && str_contains($rc, "QA Tea {$sfx}") && str_contains($rc, '540.00') && str_contains($rc, '1,000.00') && str_contains($rc, '460.00'));
    $check('receipt prints the acknowledgement wording', str_contains($rc, 'ACKNOWLEDGEMENT RECEIPT') && str_contains($rc, 'not an official receipt'));

    echo "\nVoid\n";
    $page = $fin->get("/sales/{$saleId}");
    $r = $fin->post("/sales/{$saleId}/void", ['_token' => Browser::token($page), 'void_reason' => 'QA finance should be refused']);
    $check('finance cannot void (403)', $r['status'] === 403, (string) $r['status']);
    $page = $own->get("/sales/{$saleId}");
    $r = $own->post("/sales/{$saleId}/void", ['_token' => Browser::token($page), 'void_reason' => 'QA: customer returned the items']);
    $check('owner voids the sale', $db->fetchValue('SELECT status FROM sales_orders WHERE id = ?', [$saleId]) === 'voided');
    $check('stock returned: Tea 5 → 8, Soap 1 → 2', $stock($a) === 8 && $stock($b) === 2, $stock($a) . '/' . $stock($b));
    $check('the payment was reversed in the funds ledger', (int) $db->fetchValue("SELECT COUNT(*) FROM payments WHERE sales_order_id = ? AND status = 'reversed'", [$saleId]) === 1
        && (int) $db->fetchValue("SELECT COUNT(*) FROM funds_transactions WHERE txn_type = 'reversal' AND source_type = 'payments' AND source_id IN (SELECT id FROM payments WHERE sales_order_id = ?)", [$saleId]) === 1);
    $check('voided receipt is marked VOIDED', str_contains($own->get("/sales/{$saleId}/receipt")['body'], 'VOIDED'));
} finally {
    $db->execute("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'security.ip_max_failures'", [$ipSetting ?? '20']);
    foreach ($users as $id) {
        try {
            (new AccountService($db))->deactivate($id);
        } catch (Throwable) {
        }
    }
}
echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
