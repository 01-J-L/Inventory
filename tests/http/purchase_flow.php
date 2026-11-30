<?php

declare(strict_types=1);

/*
 * End-to-end stock-in flow over real HTTP: record → double submit → duplicate
 * invoice → pay (Finance) → reversal order rules → reverse.
 *
 *   php tests/http/purchase_flow.php http://localhost/naturganic-pos/public
 *
 * It WRITES purchases, stock and payments, so it runs only when the database
 * in .env ends in "_qa" (a throwaway copy). See README §4.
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
use App\Services\ProductService;
use App\Services\SupplierService;

App::boot();
restore_exception_handler();

$base = rtrim($argv[1] ?? (string) Config::get('app.url'), '/');
$dbName = (string) Config::get('database.database', '');
if (Config::get('app.env') === 'production' || !str_ends_with($dbName, '_qa')) {
    fwrite(STDERR, "Refused: this script writes stock and payments. Point DB_DATABASE at a throwaway copy whose name ends in _qa (now: {$dbName}).\n");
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
$password = 'Qa-Flow-2026-' . $sfx;
$users = [];
foreach (['warehouse', 'finance', 'owner'] as $role) {
    $users[$role] = $db->insert('users', [
        'role_id' => (int) $db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
        'username' => "qaf_{$role}_{$sfx}", 'email' => "qaf_{$role}_{$sfx}@qa.invalid", 'full_name' => 'QA ' . ucfirst($role),
        'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 0,
    ]);
}
$ipSetting = $db->fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'security.ip_max_failures'");
$db->execute("UPDATE system_settings SET setting_value = '1000' WHERE setting_key = 'security.ip_max_failures'");

$supplier = (new SupplierService($db))->create(['name' => "QA Supplier {$sfx}"], $users['owner']);
$ps = new ProductService($db);
$a = $ps->create(['name' => "QA Flow A {$sfx}", 'reorder_level' => '5', 'status' => 'draft'], $users['owner']);
$b = $ps->create(['name' => "QA Flow B {$sfx}", 'reorder_level' => '5', 'status' => 'draft'], $users['owner']);
$account = (int) ($db->fetchValue('SELECT id FROM financial_accounts WHERE is_active = 1 ORDER BY id LIMIT 1') ?: 0);
$stock = static fn (int $id): int => (int) $db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$id]);
$today = (new DateTimeImmutable('now', new DateTimeZone((string) Config::get('app.timezone', 'Asia/Manila'))))->format('Y-m-d');

echo "Stock-in flow against {$base} (database {$dbName})\n";
try {
    $wh = new Browser($base);
    $wh->login("qaf_warehouse_{$sfx}", $password);
    $fin = new Browser($base);
    $fin->login("qaf_finance_{$sfx}", $password);

    echo "\nRecording\n";
    $page = $wh->get('/purchases/create');
    $key = $formKey($page);
    $check('form carries a one-time key', $key !== '');
    $fields = [
        '_token' => Browser::token($page), 'idempotency_key' => $key,
        'supplier_id' => (string) $supplier, 'purchase_date' => $today, 'supplier_invoice_no' => "QA-INV-{$sfx}", 'remarks' => 'QA flow', 'discount' => '',
        'items' => [
            ['product_id' => (string) $a, 'qty' => '24', 'unit_cost' => '85.50', 'discount' => ''],
            ['product_id' => (string) $b, 'qty' => '10', 'unit_cost' => '40', 'discount' => '20'],
            ['product_id' => '', 'qty' => '', 'unit_cost' => '', 'discount' => ''],
        ],
    ];
    $r = $wh->post('/purchases', $fields);
    $ok = $r['status'] === 302 && preg_match('#/purchases/(\d+)$#', $location($r), $m);
    $check('saving redirects to the new purchase', (bool) $ok, $r['status'] . ' ' . $location($r));
    $poId = (int) ($m[1] ?? 0);
    $show = $follow($wh, $r)['body'];
    $check('success message shown', str_contains($show, 'Stock-in saved'));
    $check('stock went up: A 0 → 24, B 0 → 10', $stock($a) === 24 && $stock($b) === 10, $stock($a) . '/' . $stock($b));
    $row = $db->fetch('SELECT * FROM purchases WHERE id = ?', [$poId]) ?? [];
    $check('total computed on the server: 24 × 85.50 + (10 × 40 − 20) = 2,432.00', ($row['total'] ?? '') === '2432.00', (string) ($row['total'] ?? ''));
    $check('recorded by the warehouse user', (int) ($row['created_by'] ?? 0) === $users['warehouse']);
    $check('two purchase movements written', (int) $db->fetchValue("SELECT COUNT(*) FROM inventory_movements m JOIN purchase_items i ON m.source_type = 'purchase_items' AND m.source_id = i.id WHERE i.purchase_id = ?", [$poId]) === 2);

    echo "\nDuplicates\n";
    $r2 = $wh->post('/purchases', $fields);
    $check('sending the same form again opens the same purchase', str_ends_with($location($r2), "/purchases/{$poId}"), $location($r2));
    $check('...and says it was already saved', str_contains($follow($wh, $r2)['body'], 'already saved'));
    $check('...and stock was not added twice', $stock($a) === 24 && $stock($b) === 10, $stock($a) . '/' . $stock($b));
    $page = $wh->get('/purchases/create');
    $r3 = $wh->post('/purchases', ['idempotency_key' => $formKey($page), '_token' => Browser::token($page)] + $fields);
    $back = $follow($wh, $r3)['body'];
    $check('same supplier invoice with a new form is refused', str_contains($location($r3), '/purchases/create') && str_contains($back, 'already recorded as'), $location($r3));
    $check('...with the typed lines kept', str_contains($back, 'value="85.50"'));

    echo "\nWho sees what\n";
    $whShow = $wh->get("/purchases/{$poId}")['body'];
    $check('warehouse: costs and reverse form, no payments or balance', str_contains($whShow, '₱2,432.00') && str_contains($whShow, 'Reverse this purchase') && !str_contains($whShow, 'Payments to supplier') && !str_contains($whShow, 'Balance'));
    $finShow = $fin->get("/purchases/{$poId}");
    $check('finance: payment form, no reverse form', str_contains($finShow['body'], 'Record a payment') && !str_contains($finShow['body'], 'Reverse this purchase'));
    $check('printable record has signature lines', str_contains($whShow, 'Received by:') && str_contains($whShow, 'data-print'));

    echo "\nPaying\n";
    if ($account === 0) {
        $check('an active financial account exists to pay from', false, 'none');
    } else {
        $r = $fin->post("/purchases/{$poId}/payments", ['_token' => Browser::token($finShow), 'amount' => '500', 'financial_account_id' => (string) $account,
            'payment_method' => 'cash', 'payment_date' => $today, 'reference_no' => '', 'remarks' => 'QA']);
        $row = $db->fetch('SELECT amount_paid, payment_status FROM purchases WHERE id = ?', [$poId]) ?? [];
        $check('partial payment recorded', $r['status'] === 302 && ($row['amount_paid'] ?? '') === '500.00' && ($row['payment_status'] ?? '') === 'partial', json_encode($row));
        $payId = (int) $db->fetchValue('SELECT id FROM supplier_payments WHERE purchase_id = ? ORDER BY id DESC LIMIT 1', [$poId]);
        $check('money left the account (funds ledger)', (int) $db->fetchValue("SELECT COUNT(*) FROM funds_transactions WHERE source_type = 'supplier_payments' AND source_id = ? AND direction = 'out'", [$payId]) === 1);
        $page = $fin->get("/purchases/{$poId}");
        $r = $fin->post("/purchases/{$poId}/payments", ['_token' => Browser::token($page), 'amount' => '5000', 'financial_account_id' => (string) $account,
            'payment_method' => 'cash', 'payment_date' => $today]);
        $check('paying more than owed is refused', str_contains($follow($fin, $r)['body'], 'still owed'));

        echo "\nReversing\n";
        $page = $wh->get("/purchases/{$poId}");
        $r = $wh->post("/purchases/{$poId}/reverse", ['_token' => Browser::token($page), 'reversal_reason' => 'QA: try before payments are reversed']);
        $check('reversal refused while a payment is posted', str_contains($follow($wh, $r)['body'], 'reverse those payments') && $stock($a) === 24);
        $page = $fin->get("/purchases/{$poId}");
        $r = $fin->post("/purchases/{$poId}/payments/{$payId}/reverse", ['_token' => Browser::token($page), 'reversal_reason' => 'QA: wrong amount']);
        $check('finance reverses the payment', ($db->fetchValue('SELECT payment_status FROM purchases WHERE id = ?', [$poId])) === 'unpaid');
    }
    $page = $wh->get("/purchases/{$poId}");
    $r = $wh->post("/purchases/{$poId}/reverse", ['_token' => Browser::token($page), 'reversal_reason' => 'QA: entered for testing']);
    $check('warehouse reverses the purchase', $db->fetchValue('SELECT status FROM purchases WHERE id = ?', [$poId]) === 'reversed');
    $check('stock taken back out: A 24 → 0, B 10 → 0', $stock($a) === 0 && $stock($b) === 0, $stock($a) . '/' . $stock($b));
    $check('reversed record says so', str_contains($follow($wh, $r)['body'], 'Reversed'));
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
