<?php

declare(strict_types=1);

/*
 * End-to-end distributor flow over real HTTP: Owner registers a distributor,
 * Finance sells to it on credit and receives payments, profit stays frozen
 * when costs change, Owner reverses a payment on account.
 *
 *   php tests/http/distributor_flow.php http://localhost/naturganic-pos/public
 *
 * It WRITES data, so it runs only when the database in .env ends in "_qa".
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
    fwrite(STDERR, "Refused: this script writes data. Point DB_DATABASE at a throwaway copy whose name ends in _qa (now: {$dbName}).\n");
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
$password = 'Qa-Dist-2026-' . $sfx;
$users = [];
foreach (['finance', 'owner', 'warehouse'] as $role) {
    $users[$role] = $db->insert('users', [
        'role_id' => (int) $db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
        'username' => "qad_{$role}_{$sfx}", 'email' => "qad_{$role}_{$sfx}@qa.invalid", 'full_name' => 'QA ' . ucfirst($role),
        'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 0,
    ]);
}
$ipSetting = $db->fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'security.ip_max_failures'");
$db->execute("UPDATE system_settings SET setting_value = '1000' WHERE setting_key = 'security.ip_max_failures'");
$p = (new ProductService($db))->create(['name' => "QA Flow Tea {$sfx}", 'unit' => 'pack', 'cost_price' => '60.00', 'selling_price' => '100.00', 'reorder_level' => '1', 'status' => 'active'], $users['owner']);
(new InventoryService($db))->adjust(['product_id' => (string) $p, 'type' => 'opening', 'qty' => '30', 'unit_cost' => '60', 'reason' => 'QA opening'], $users['owner']);
$cash = (int) ($db->fetchValue("SELECT id FROM financial_accounts WHERE is_active = 1 ORDER BY id LIMIT 1") ?: 0);

echo "Distributor flow against {$base} (database {$dbName})\n";
try {
    $own = new Browser($base);
    $own->login("qad_owner_{$sfx}", $password, '/', 'owner');
    $fin = new Browser($base);
    $fin->login("qad_finance_{$sfx}", $password);
    $wh = new Browser($base);
    $wh->login("qad_warehouse_{$sfx}", $password);

    echo "\nRegistering\n";
    $page = $own->get('/distributors/create');
    $r = $own->post('/distributors', ['_token' => Browser::token($page), 'name' => "QA Dist {$sfx}", 'distributor_type' => 'distributor',
        'contact_person' => 'Lea', 'phone' => '0917 000 1111', 'credit_allowed' => '1']);
    $dId = preg_match('#/distributors/(\d+)$#', $location($r), $m) ? (int) $m[1] : 0;
    $check('owner registers a distributor', $dId > 0, $r['status'] . ' ' . $location($r));
    $check('it appears at the POS for Finance', str_contains($fin->get('/pos')['body'], "QA Dist {$sfx}"));
    $check('warehouse cannot open it (403)', $wh->get("/distributors/{$dId}")['status'] === 403);

    echo "\nSelling on credit\n";
    $sell = static function (int $qty, string $paid, string $disc = '') use ($fin, $formKey, $p, $dId, $cash): void {
        $page = $fin->get('/pos');
        $fin->post('/pos/checkout', ['_token' => Browser::token($page), 'idempotency_key' => $formKey($page), 'customer_type' => 'distributor',
            'distributor_id' => (string) $dId, 'amount_paid' => $paid, 'payment_method' => 'cash', 'financial_account_id' => (string) $cash,
            'order_discount' => $disc, 'items' => [['product_id' => (string) $p, 'qty' => (string) $qty, 'expected_price' => '100.00', 'discount' => '']]]);
    };
    $sell(5, '100', '50');   // 500 − 50 = 450, paid 100; cost 300; profit 150
    $sell(2, '0');           // 200 on credit; cost 120; profit 80
    $pageBody = $fin->get("/distributors/{$dId}")['body'];
    $check('sales ₱650.00, gross profit ₱230.00, margin 35.4%', str_contains($pageBody, '₱650.00') && str_contains($pageBody, '₱230.00') && str_contains($pageBody, '35.4%'));
    $check('balance ₱550.00 owed, history lists both sales', str_contains($pageBody, '₱550.00') && substr_count($pageBody, 'Sale <a href') === 2);

    echo "\nProfit is frozen\n";
    $db->execute("UPDATE products SET cost_price = '95.00' WHERE id = ?", [$p]);
    $db->execute("UPDATE products SET avg_cost = '95.0000' WHERE id = ?", [$p]);
    $after = $fin->get("/distributors/{$dId}")['body'];
    $check('after the cost rises to ₱95, past profit is still ₱230.00 and cost per unit still ₱60.00', str_contains($after, '₱230.00') && str_contains($after, '₱60.00'));

    echo "\nPayments\n";
    $page = $fin->get("/distributors/{$dId}");
    $r = $fin->post("/distributors/{$dId}/payments", ['_token' => Browser::token($page), 'amount' => '600', 'payment_method' => 'cash',
        'financial_account_id' => (string) $cash, 'reference_no' => '', 'remarks' => 'QA', 'apply' => '1']);
    $msg = $follow($fin, $r)['body'];
    $check('finance receives ₱600: applied to both sales, ₱50 kept as credit', str_contains($msg, 'Applied to') && str_contains($msg, '₱50.00 kept on account'));
    $open = (int) $db->fetchValue("SELECT COUNT(*) FROM sales_orders WHERE distributor_id = ? AND payment_status <> 'paid'", [$dId]);
    $check('no unpaid sales left', $open === 0);
    $check('page shows ₱50.00 credit', str_contains($msg, '₱50.00 credit') || str_contains($msg, '₱50.00</span> <span class="small text-body-secondary">credit'));
    $pid = (int) $db->fetchValue('SELECT id FROM payments WHERE distributor_id = ? AND sales_order_id IS NULL ORDER BY id DESC LIMIT 1', [$dId]);
    $page = $fin->get("/distributors/{$dId}");
    $r = $fin->post("/distributors/{$dId}/payments/{$pid}/reverse", ['_token' => Browser::token($page), 'reversal_reason' => 'QA finance should be refused']);
    $check('finance cannot reverse a payment on account (403)', $r['status'] === 403, (string) $r['status']);
    $page = $own->get("/distributors/{$dId}");
    $r = $own->post("/distributors/{$dId}/payments/{$pid}/reverse", ['_token' => Browser::token($page), 'reversal_reason' => 'QA: entered twice']);
    $check('owner reverses it: balance back to settled', $db->fetchValue('SELECT status FROM payments WHERE id = ?', [$pid]) === 'reversed'
        && str_contains($follow($own, $r)['body'], 'Settled'));

    echo "\nStatement and access\n";
    $stmt = $fin->get("/distributors/{$dId}?print=1&from=" . date('Y-m-01'))['body'];
    $check('printable statement with balance brought forward', str_contains($stmt, 'Statement of account') && str_contains($stmt, 'Balance brought forward'));
    $page = $fin->get("/distributors/{$dId}");
    $r = $fin->post("/distributors/{$dId}", ['_token' => Browser::token($page), '_method' => 'PUT', 'name' => 'Renamed by Finance', 'distributor_type' => 'distributor']);
    $check('finance cannot edit (403) and the name is unchanged', $r['status'] === 403 && $db->fetchValue('SELECT name FROM distributors WHERE id = ?', [$dId]) === "QA Dist {$sfx}");
    $page = $own->get("/distributors/{$dId}/edit");
    $r = $own->post("/distributors/{$dId}", ['_token' => Browser::token($page), '_method' => 'PUT', 'name' => "QA Dist {$sfx}", 'distributor_type' => 'distributor',
        'contact_person' => 'Lea', 'phone' => '0917 000 1111', 'credit_allowed' => '0']);
    $check('owner turns off credit', (int) $db->fetchValue('SELECT credit_allowed FROM distributors WHERE id = ?', [$dId]) === 0);
    $page = $fin->get('/pos');
    $r = $fin->post('/pos/checkout', ['_token' => Browser::token($page), 'idempotency_key' => $formKey($page), 'customer_type' => 'distributor',
        'distributor_id' => (string) $dId, 'amount_paid' => '0', 'payment_method' => 'cash', 'financial_account_id' => (string) $cash,
        'items' => [['product_id' => (string) $p, 'qty' => '1', 'expected_price' => '100.00', 'discount' => '']]]);
    $check('...so the POS refuses a credit sale to them', str_contains($follow($fin, $r)['body'], 'credit is not allowed'));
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
