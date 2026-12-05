<?php

declare(strict_types=1);

/*
 * End-to-end over real HTTP for the 0011 round: Naturganic → distributor
 * sales at the distributor price, distributor stock, the distributor's own
 * (downstream) sales kept apart from Naturganic, historical cost protection,
 * every report (screen + CSV/Excel), the analytics dashboard, navigation and
 * permissions.
 *
 *   php tests/http/downstream_flow.php http://localhost/naturganic-pos/public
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
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Services\ReportService;

App::boot();
// Fixtures below are created in Naturganic (0013), as a signed-in Naturganic user would.
\App\Support\BusinessContext::set(\App\Core\Database::instance()->fetch("SELECT * FROM businesses WHERE code = 'MAIN'"));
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
        $to = 'http://' . (parse_url($base, PHP_URL_HOST) ?: 'localhost') . (parse_url($base, PHP_URL_PORT) ? ':' . parse_url($base, PHP_URL_PORT) : '') . $to;
    }
    return $b->get($to);
};
$formKey = static fn (array $page): string => preg_match('/name="idempotency_key" value="([0-9a-f]{64})"/', $page['body'], $m) ? $m[1] : '';
$noError = static fn (array $r): bool => $r['status'] === 200 && !str_contains($r['body'], 'Something went wrong') && !str_contains($r['body'], 'Fatal error');

$db = Database::instance();
$sfx = bin2hex(random_bytes(3));
$password = 'Qa-Down-2026-' . $sfx;
$users = [];
foreach (['finance', 'owner', 'warehouse'] as $role) {
    $users[$role] = $db->insert('users', [
        'business_id' => 1,
        'role_id' => (int) $db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
        'username' => "qadn_{$role}_{$sfx}", 'email' => "qadn_{$role}_{$sfx}@qa.invalid", 'full_name' => 'QA DN ' . ucfirst($role),
        'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 0,
    ]);
}
$db->execute("UPDATE system_settings SET setting_value = '1000' WHERE setting_key = 'security.ip_max_failures'");
$p = (new ProductService($db))->create(['name' => "QA Down Tea {$sfx}", 'unit' => 'pack', 'cost_price' => '100.00', 'selling_price' => '150.00',
    'distributor_price' => '120.00', 'reorder_level' => '1', 'status' => 'active'], $users['owner']);
(new InventoryService($db))->adjust(['product_id' => (string) $p, 'type' => 'opening', 'qty' => '50', 'unit_cost' => '100', 'reason' => 'QA opening'], $users['owner']);
$cash = (int) ($db->fetchValue('SELECT id FROM financial_accounts WHERE is_active = 1 ORDER BY id LIMIT 1') ?: 0);

$naturganic = static fn (): array => [
    'revenue' => (string) $db->fetchValue("SELECT COALESCE(SUM(total), 0) FROM sales_orders WHERE status = 'completed'"),
    'payments' => (string) $db->fetchValue("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'posted'"),
    'funds' => (string) $db->fetchValue("SELECT COALESCE(SUM(IF(direction = 'in', amount, -amount)), 0) FROM funds_transactions"),
    'stock' => (int) $db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$p]),
];

echo "Distributor sales and cost history against {$base} (database {$dbName})\n";
try {
    $own = new Browser($base);
    $own->login("qadn_owner_{$sfx}", $password);
    $fin = new Browser($base);
    $fin->login("qadn_finance_{$sfx}", $password);
    $wh = new Browser($base);
    $wh->login("qadn_warehouse_{$sfx}", $password);

    echo "\nNavigation and permissions\n";
    $home = $fin->get('/');
    foreach (['Main sales', 'Distributor sales', 'Distributor inventory', 'Distributor payments', 'Distributor reports'] as $label) {
        $check("finance menu shows \"{$label}\"", str_contains($home['body'], '>' . $label . '<') || str_contains($home['body'], $label));
    }
    $whHome = $wh->get('/');
    $check('warehouse menu has Product cost history but no distributor sales', str_contains($whHome['body'], 'Product cost history') && !str_contains($whHome['body'], 'Distributor sales'));
    $check('warehouse gets 403 on distributor sales and stock', $wh->get('/distributor-sales')['status'] === 403 && $wh->get('/distributor-stock')['status'] === 403);
    $check('warehouse can open the cost history (items.view)', $noError($wh->get('/products/cost-history')));
    $check('warehouse sees no analytics on the dashboard (no reports.view)', !str_contains($whHome['body'], 'Business analytics'));

    echo "\nRegister a distributor and sell to it (Naturganic → distributor)\n";
    $page = $own->get('/distributors/create');
    $r = $own->post('/distributors', ['_token' => Browser::token($page), 'name' => "QA Down Dist {$sfx}", 'distributor_type' => 'distributor', 'credit_allowed' => '1']);
    $dId = preg_match('#/distributors/(\d+)$#', $location($r), $m) ? (int) $m[1] : 0;
    $check('owner registers a distributor', $dId > 0, $r['status'] . ' ' . $location($r));
    $pos = $fin->get('/pos');
    $check('POS carries the distributor price for the cart', str_contains($pos['body'], '"distPrice":"120.00"'));
    $retailKey = $formKey($pos);
    $r = $fin->post('/pos/checkout', ['_token' => Browser::token($pos), 'idempotency_key' => $retailKey, 'customer_type' => 'distributor', 'distributor_id' => (string) $dId,
        'amount_paid' => '0', 'payment_method' => 'cash', 'financial_account_id' => (string) $cash,
        'items' => [['product_id' => (string) $p, 'qty' => '10', 'expected_price' => '150.00', 'discount' => '']]]);
    $check('a cart priced at retail for a registered distributor is refused', str_contains($location($r), '/pos') && str_contains($follow($fin, $r)['body'], 'changed to'), $location($r));
    $pos = $fin->get('/pos');
    $r = $fin->post('/pos/checkout', ['_token' => Browser::token($pos), 'idempotency_key' => $formKey($pos), 'customer_type' => 'distributor', 'distributor_id' => (string) $dId,
        'amount_paid' => '500', 'payment_method' => 'cash', 'financial_account_id' => (string) $cash,
        'items' => [['product_id' => (string) $p, 'qty' => '10', 'expected_price' => '120.00', 'discount' => '']]]);
    $soId = preg_match('#/sales/(\d+)#', $location($r), $m) ? (int) $m[1] : 0;
    $check('sale at the distributor price is saved (10 × ₱120)', $soId > 0 && (string) $db->fetchValue('SELECT total FROM sales_orders WHERE id = ?', [$soId]) === '1200.00', $location($r));
    $check('Naturganic stock deducted once (50 → 40)', (int) $db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$p]) === 40);
    $stockPage = $fin->get('/distributor-stock');
    $check('distributor inventory page shows the 10 units and links the sale', $noError($stockPage) && str_contains($stockPage['body'], "QA Down Tea {$sfx}")
        && str_contains($stockPage['body'], (string) $db->fetchValue('SELECT order_number FROM sales_orders WHERE id = ?', [$soId])));

    echo "\nThe distributor sells to its own customer (downstream)\n";
    $before = $naturganic();
    $owedBefore = (string) $db->fetchValue("SELECT (SELECT COALESCE(SUM(total), 0) FROM sales_orders WHERE distributor_id = ? AND status = 'completed')
        - (SELECT COALESCE(SUM(p.amount), 0) FROM payments p LEFT JOIN sales_orders o ON o.id = p.sales_order_id WHERE p.status = 'posted' AND (p.distributor_id = ? OR o.distributor_id = ?))", [$dId, $dId, $dId]);
    $form = $fin->get('/distributor-sales/create?distributor=' . $dId);
    $check('the sale form opens with the distributor\'s stock', $noError($form) && str_contains($form['body'], 'data-held="10"') && str_contains($form['body'], 'distributor_sale.js'));
    $r = $fin->post('/distributor-sales', ['_token' => Browser::token($form), 'idempotency_key' => $formKey($form), 'distributor_id' => (string) $dId,
        'seller_name' => 'Lance', 'customer_name' => 'Aling Nena', 'customer_contact' => '', 'discount' => '', 'amount_paid' => '300', 'payment_method' => 'cash',
        'reference_no' => '', 'remarks' => '', 'items' => [['product_id' => (string) $p, 'qty' => '4', 'unit_price' => '160.00', 'discount' => '']]]);
    $dsId = preg_match('#/distributor-sales/(\d+)$#', $location($r), $m) ? (int) $m[1] : 0;
    $check('downstream sale saved (4 × ₱160 = ₱640, cost 4 × ₱120)', $dsId > 0 && $db->fetch('SELECT total, cost_total, gross_profit FROM distributor_sales WHERE id = ?', [$dsId]) == ['total' => '640.00', 'cost_total' => '480.00', 'gross_profit' => '160.00'], $location($r));
    $check('Naturganic revenue, payments, cash and stock unchanged', $naturganic() === $before, json_encode([$before, $naturganic()]));
    $owedAfter = (string) $db->fetchValue("SELECT (SELECT COALESCE(SUM(total), 0) FROM sales_orders WHERE distributor_id = ? AND status = 'completed')
        - (SELECT COALESCE(SUM(p.amount), 0) FROM payments p LEFT JOIN sales_orders o ON o.id = p.sales_order_id WHERE p.status = 'posted' AND (p.distributor_id = ? OR o.distributor_id = ?))", [$dId, $dId, $dId]);
    $check('what the distributor owes Naturganic did not change (₱700)', $owedBefore === $owedAfter && $owedAfter === '700.00', "{$owedBefore} → {$owedAfter}");
    $show = $fin->get("/distributor-sales/{$dsId}");
    $check('detail page: DS- number, seller and encoder kept apart', $noError($show) && preg_match('/DS-\d{8}-\d{4}/', $show['body']) === 1 && str_contains($show['body'], 'Sold by <strong>Lance')
        && str_contains($show['body'], 'Encoded by QA DN Finance'));
    $rec = $fin->get("/distributor-sales/{$dsId}/receipt");
    $check('printable sales record names the distributor and is not a Naturganic receipt', $noError($rec) && str_contains($rec['body'], 'SALES RECORD') && str_contains($rec['body'], 'not a'));
    $check('finance sees no void form (needs sales.void)', !str_contains($show['body'], 'Void this sale'));
    $r = $fin->post("/distributor-sales/{$dsId}/void", ['_token' => Browser::token($show), 'void_reason' => 'Trying']);
    $check('finance cannot void a downstream sale (403)', $r['status'] === 403, (string) $r['status']);
    $r = $fin->post("/distributor-sales/{$dsId}/payments", ['_token' => Browser::token($show), 'amount_paid' => '340', 'payment_method' => 'gcash', 'reference_no' => 'GC-9']);
    $check('finance records the rest of the collection (paid)', (string) $db->fetchValue('SELECT payment_status FROM distributor_sales WHERE id = ?', [$dsId]) === 'paid');
    $check('...still nothing on the Naturganic side', $naturganic() === $before);
    $form = $fin->get('/distributor-sales/create');
    $r = $fin->post('/distributor-sales', ['_token' => Browser::token($form), 'idempotency_key' => $formKey($form), 'distributor_id' => (string) $dId, 'seller_name' => 'Lance',
        'items' => [['product_id' => (string) $p, 'qty' => '7', 'unit_price' => '160.00']]]);
    $check('overselling the distributor\'s stock is refused ("only 6")', str_contains($follow($fin, $r)['body'], 'only 6'));
    $r = $fin->post('/distributor-sales', ['idempotency_key' => $formKey($form), 'distributor_id' => (string) $dId, 'seller_name' => 'X', 'items' => [['product_id' => (string) $p, 'qty' => '1', 'unit_price' => '1']]]);
    $check('a POST without the CSRF token is refused (419)', $r['status'] === 419, (string) $r['status']);

    echo "\nVoiding keeps the chain consistent\n";
    $sale = $own->get("/sales/{$soId}");
    $r = $own->post("/sales/{$soId}/void", ['_token' => Browser::token($sale), 'void_reason' => 'Wrong customer entirely']);
    $check('owner cannot void the Naturganic sale while the distributor resold part of it', str_contains($follow($own, $r)['body'], 'already resold'));
    $show = $own->get("/distributor-sales/{$dsId}");
    $r = $own->post("/distributor-sales/{$dsId}/void", ['_token' => Browser::token($show), 'void_reason' => 'Customer returned all']);
    $check('owner voids the downstream sale: units back to the distributor (10)', (int) $db->fetchValue('SELECT qty FROM distributor_inventory WHERE distributor_id = ? AND product_id = ?', [$dId, $p]) === 10);
    $sale = $own->get("/sales/{$soId}");
    $own->post("/sales/{$soId}/void", ['_token' => Browser::token($sale), 'void_reason' => 'Wrong customer entirely']);
    $check('then the Naturganic sale can be voided: stock back to 50, distributor holds 0',
        (int) $db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$p]) === 50 && (int) $db->fetchValue('SELECT qty FROM distributor_inventory WHERE distributor_id = ? AND product_id = ?', [$dId, $p]) === 0);

    echo "\nHistorical cost protection through the product form\n";
    $pos = $fin->get('/pos');
    $r = $fin->post('/pos/checkout', ['_token' => Browser::token($pos), 'idempotency_key' => $formKey($pos), 'customer_type' => 'walk_in', 'customer_name' => '',
        'payment_method' => 'cash', 'financial_account_id' => (string) $cash, 'items' => [['product_id' => (string) $p, 'qty' => '2', 'expected_price' => '150.00', 'discount' => '']]]);
    $oldSale = preg_match('#/sales/(\d+)#', $location($r), $m) ? (int) $m[1] : 0;
    $oldLine = $db->fetch('SELECT unit_cost, line_cost, line_profit FROM sales_order_items WHERE sales_order_id = ?', [$oldSale]);
    $oldReceipt = $fin->get("/sales/{$oldSale}/receipt")['body'];
    $edit = $own->get("/products/{$p}/edit");
    $check('edit form carries the cost-change confirmation block', str_contains($edit['body'], 'price-change-block') && str_contains($edit['body'], 'product_form.js'));
    $fields = ['_token' => Browser::token($edit), '_method' => 'PUT', 'name' => "QA Down Tea {$sfx}", 'sku' => (string) $db->fetchValue('SELECT sku FROM products WHERE id = ?', [$p]),
        'unit' => 'pack', 'cost_price' => '120.00', 'selling_price' => '150.00', 'distributor_price' => '120.00', 'reorder_level' => '1', 'status' => 'active'];
    $r = $own->post("/products/{$p}", $fields);
    $back = $follow($own, $r)['body'];
    $check('a new cost without reason and confirmation is refused, nothing saved', str_contains($back, 'reason for the new cost') && (string) $db->fetchValue('SELECT cost_price FROM products WHERE id = ?', [$p]) === '100.00');
    $edit = $own->get("/products/{$p}/edit");
    $r = $own->post("/products/{$p}", ['_token' => Browser::token($edit), 'price_change_reason' => 'Supplier price increase', 'confirm_cost_change' => '1'] + $fields);
    $check('with a reason and confirmation the cost changes to ₱120', (string) $db->fetchValue('SELECT cost_price FROM products WHERE id = ?', [$p]) === '120.00', $location($r));
    $check('average cost of stock on hand not rewritten (₱100.0000)', (string) $db->fetchValue('SELECT avg_cost FROM products WHERE id = ?', [$p]) === '100.0000');
    $check('the old sale line, profit and receipt are unchanged',
        $db->fetch('SELECT unit_cost, line_cost, line_profit FROM sales_order_items WHERE sales_order_id = ?', [$oldSale]) === $oldLine
        && preg_replace('/Printed [^<]+/', '', $fin->get("/sales/{$oldSale}/receipt")['body']) === preg_replace('/Printed [^<]+/', '', $oldReceipt));
    $hist = $own->get('/products/cost-history?product=' . $p);
    $check('cost history page shows ₱100 → ₱120, the reason and who', $noError($hist) && str_contains($hist['body'], 'Supplier price increase') && str_contains($hist['body'], '₱120.00') && str_contains($hist['body'], 'QA DN Owner'));

    echo "\nReports: every report on screen and exported\n";
    $today = (new DateTimeImmutable('now', new DateTimeZone((string) Config::get('app.timezone', 'Asia/Manila'))))->format('Y-m-d');
    foreach (array_keys(ReportService::REPORTS) as $slug) {
        $q = '?from=' . substr($today, 0, 8) . '01&to=' . $today;
        $page = $own->get("/reports/{$slug}{$q}");
        $csv = $own->get("/reports/{$slug}/export{$q}&format=csv");
        $ok = $noError($page) && $csv['status'] === 200 && str_contains($csv['headers']['content-type'][0] ?? '', 'text/csv');
        $check("{$slug}: page 200 and CSV export", $ok, $page['status'] . '/' . $csv['status']);
    }
    $x = $own->get('/reports/downstream-sales/export?format=xlsx');
    $check('Excel export of downstream sales', $x['status'] === 200 && str_starts_with($x['body'], 'PK'), (string) $x['status']);
    $groups = $own->get('/reports?group=Distributors');
    $check('"Distributor reports" lists the four distributor reports only', $noError($groups) && str_contains($groups['body'], 'Distributor downstream sales')
        && str_contains($groups['body'], 'Distributor balances') && !str_contains($groups['body'], 'Inventory valuation'));
    $check('finance (no export permission) cannot export', $fin->get('/reports/net-profit/export?format=csv')['status'] === 403);

    echo "\nDashboard analytics\n";
    $dash = $own->get('/');
    $check('owner dashboard renders the analytics with charts', $noError($dash) && str_contains($dash['body'], 'Business analytics') && substr_count($dash['body'], 'data-chart="chart-') >= 10
        && str_contains($dash['body'], 'chart.umd.min.js'));
    foreach (['Total sales', 'Direct customer sales', 'Sales to distributors', 'Distributor downstream sales', 'Total purchases', 'Gross profit', 'Total expenses', 'Net profit',
        'Inventory value', 'Outstanding distributor balances', 'Total collections'] as $card) {
        $check("card \"{$card}\"", str_contains($dash['body'], $card));
    }
    $check('filters by distributor and product work', $noError($own->get("/?from=" . substr($today, 0, 5) . "01-01&to={$today}&distributor={$dId}&product={$p}")));
    $check('bad filter values are ignored, not errors', $noError($own->get('/?from=2026-13-45&to=abc&distributor=x&product=-1')));
} catch (Throwable $e) {
    $check('flow finished without an exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
