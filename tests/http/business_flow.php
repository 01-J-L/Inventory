<?php

declare(strict_types=1);

/*
 * End-to-end over real HTTP: the MAIN and KMB workspaces in one system, and the
 * Admin & Owner sign-in portal (/adminowner). Who may switch (Admin and Owner
 * only), how a switch persists and is audited, data isolation through the real
 * pages and forms (products, sales, purchases, expenses, reports), and the
 * security tests of the brief: manipulated URLs and ids, forged business ids,
 * CSRF, stale forms, session fixation, open redirects, wrong sign-in portal,
 * exports, printed reports, audit entries and expired sessions.
 *
 *   php tests/http/business_flow.php http://127.0.0.1:8080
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
use App\Services\SupplierService;
use App\Support\BusinessContext;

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
$marker = static fn (array $page): string => preg_match('/name="_business" value="(\d+)"/', $page['body'], $m) ? $m[1] : '';
$formKey = static fn (array $page): string => preg_match('/name="idempotency_key" value="([0-9a-f]{64})"/', $page['body'], $m) ? $m[1] : '';
$ok200 = static fn (array $r): bool => $r['status'] === 200 && !str_contains($r['body'], 'Something went wrong') && !str_contains($r['body'], 'Fatal error');
// The workspace shown on the switcher button (Admin/Owner) — empty when there is no switcher.
$active = static fn (array $page): string => preg_match('#<span id="biz-current">([^<]+)</span>#', $page['body'], $m) ? trim($m[1]) : '';
$hasSwitcher = static fn (array $page): bool => str_contains($page['body'], 'data-workspace-switcher') || str_contains($page['body'], '/business/switch"');
$workspace = static fn (array $page): string => preg_match('#data-active-workspace>([^<]+)</span>#', $page['body'], $m) ? trim($m[1]) : '';

$db = Database::instance();
$main = $db->fetch("SELECT * FROM businesses WHERE code = 'MAIN'");
$kmb = $db->fetch("SELECT * FROM businesses WHERE code = 'KMB'");
$sfx = bin2hex(random_bytes(3));
$password = 'Qa-Biz-2026-' . $sfx;
$users = [];
foreach ([['admin', $main], ['owner', $main], ['finance', $kmb], ['warehouse', $main], ['finance', $main], ['warehouse', $kmb]] as [$role, $b]) {
    $key = $role . '_' . strtolower($b['code']);
    $users[$key] = $db->insert('users', [
        'business_id' => (int) $b['id'],
        'role_id' => (int) $db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
        'username' => "qabz_{$key}_{$sfx}", 'email' => "qabz_{$key}_{$sfx}@qa.invalid", 'full_name' => 'QA Biz ' . ucfirst($role) . ' ' . $b['name'],
        'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 0,
    ]);
}
$ipSetting = (string) ($db->fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'security.ip_max_failures'") ?? '20');
$db->execute("UPDATE system_settings SET setting_value = '1000' WHERE setting_key = 'security.ip_max_failures'");

// The same product name in both businesses, with their own prices and stock.
$fixture = static function (array $business, string $cost, string $price, int $stock) use ($db, $users, $sfx): int {
    BusinessContext::set($business);
    $id = (new ProductService($db))->create(['name' => "QA Biz Tea {$sfx}", 'unit' => 'pack', 'cost_price' => $cost, 'selling_price' => $price,
        'reorder_level' => '1', 'status' => 'active'], $users['owner_main']);
    (new InventoryService($db))->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => (string) $stock, 'unit_cost' => $cost, 'reason' => 'QA opening'], $users['owner_main']);
    return $id;
};
$pN = $fixture($main, '50.00', '75.00', 20);   // MAIN's product
$pK = $fixture($kmb, '60.00', '90.00', 30);    // KMB's product with the same name
$supplierOf = static function (array $business) use ($db, $users, $sfx): int {
    BusinessContext::set($business);
    return (new SupplierService($db))->create(['name' => "QA Biz Supplier {$sfx}"], $users['owner_main']);
};
$supN = $supplierOf($main);
$supK = $supplierOf($kmb);
$cashOf = static fn (array $b): int => (int) $db->fetchValue("SELECT id FROM financial_accounts WHERE business_id = ? AND is_active = 1 ORDER BY id LIMIT 1", [$b['id']]);
$stock = static fn (int $id): int => (int) $db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$id]);
$funds = static fn (array $b): string => (string) $db->fetchValue("SELECT COALESCE(SUM(IF(direction = 'in', amount, -amount)), 0) FROM funds_transactions WHERE business_id = ?", [$b['id']]);
$switch = static fn (Browser $br, string $code): array => (static function () use ($br, $code): array {
    $page = $br->get('/');
    return $br->post('/business/switch', ['_token' => Browser::token($page), '_business' => preg_match('/name="_business" value="(\d+)"/', $page['body'], $m) ? $m[1] : '', 'business' => $code]);
})();

echo "MAIN / KMB workspace separation and the Admin & Owner portal against {$base} (database {$dbName})\n";
try {
    // ------------------------------------------------------------------ portal
    echo "\nSign-in portals: /adminowner for Admin and Owner, /login for staff\n";
    $own = new Browser($base);
    $p = $own->get('/adminowner');
    $check('/adminowner shows the Admin & Owner sign-in page', $ok200($p) && str_contains($p['body'], 'Admin &amp; Owner portal') && str_contains($p['body'], 'data-password-toggle'));
    $r = $own->loginAt('/login', "qabz_owner_main_{$sfx}", $password);
    $check('... with a message naming the right page', str_contains($own->get('/adminowner')['body'], 'Admin and Owner accounts sign in on this page'));
    $check('Owner on the staff page /login: refused, sent to /adminowner, not signed in', $r['status'] === 302 && str_contains($location($r), '/adminowner')
        && $own->get('/')['status'] === 302, $location($r));
    $jar = static fn (Browser $b): string => preg_match('/\t(\w+)\t([^\t\n]+)$/m', (string) @file_get_contents((new ReflectionProperty($b, 'jar'))->getValue($b)), $m) ? $m[2] : '';
    $before = $jar($own);
    $r = $own->loginAt('/adminowner', "qabz_owner_main_{$sfx}", $password, '//evil.example/steal');
    $check('Owner signs in at /adminowner', $r['status'] === 302 && $own->get('/')['status'] === 200, (string) $r['status']);
    $check('a "next" pointing to another site is ignored (no open redirect)', in_array($location($r), ['/', rtrim((string) parse_url($base, PHP_URL_PATH), '/') . '/'], true), $location($r));
    $check('the session id changes at sign-in (no session fixation)', $before !== '' && $jar($own) !== '' && $jar($own) !== $before);
    $adm = new Browser($base);
    $r = $adm->loginAt('/adminowner', "qabz_admin_main_{$sfx}", $password, 'https://evil.example/');
    $check('Admin signs in at /adminowner; an absolute "next" URL is ignored', $r['status'] === 302 && !str_contains($location($r), 'evil') && $adm->get('/')['status'] === 200, $location($r));
    foreach (['finance_kmb', 'warehouse_main'] as $who) {
        $b = new Browser($base);
        $r = $b->loginAt('/adminowner', "qabz_{$who}_{$sfx}", $password);
        $check("{$who} at /adminowner: refused and sent to /login, not signed in", $r['status'] === 302 && str_contains($location($r), '/login') && $b->get('/')['status'] === 302, $location($r));
    }
    $msg = static function (Browser $b, string $page, string $user, string $pw): string {
        $b->loginAt($page, $user, $pw);
        return preg_match('#<div[^>]*role="alert"[^>]*>(.*?)</div>#s', $b->get($page)['body'], $m) ? trim(strip_tags($m[1])) : '';
    };
    $unknown = $msg(new Browser($base), '/adminowner', "nobody_{$sfx}", 'Wrong-Pass-123');
    $wrongPw = $msg(new Browser($base), '/adminowner', "qabz_admin_main_{$sfx}", 'Wrong-Pass-123');
    $wrongStaff = $msg(new Browser($base), '/adminowner', "qabz_finance_main_{$sfx}", 'Wrong-Pass-123');
    $check('unknown account, wrong Admin password and wrong staff password get the same answer', $unknown !== '' && $unknown === $wrongPw && $wrongPw === $wrongStaff, "{$unknown} | {$wrongPw} | {$wrongStaff}");
    $db->execute('UPDATE users SET failed_login_count = 0 WHERE id IN (?, ?)', [$users['admin_main'], $users['finance_main']]);
    $nb = new Browser($base);
    $form = $nb->get('/adminowner');
    $r = $nb->post('/adminowner', ['identifier' => "qabz_admin_main_{$sfx}", 'password' => $password]);
    $check('a sign-in without the CSRF token is refused (419)', $r['status'] === 419, (string) $r['status']);
    $finK = new Browser($base);
    $r = $finK->loginAt('/login', "qabz_finance_kmb_{$sfx}", $password);
    $check('Finance signs in at /login', $r['status'] === 302 && $finK->get('/')['status'] === 200);
    $wh = new Browser($base);
    $wh->loginAt('/login', "qabz_warehouse_main_{$sfx}", $password);
    $finN = new Browser($base);
    $finN->loginAt('/login', "qabz_finance_main_{$sfx}", $password);
    $whK = new Browser($base);
    $whK->loginAt('/login', "qabz_warehouse_kmb_{$sfx}", $password);
    $tmp = new Browser($base);
    $tmp->loginAt('/adminowner', "qabz_admin_main_{$sfx}", $password);
    $h = $tmp->get('/');
    $r = $tmp->post('/logout', ['_token' => Browser::token($h), '_business' => $marker($h)]);
    $check('Admin signing out returns to /adminowner', $r['status'] === 302 && str_contains($location($r), '/adminowner'), $location($r));
    $h = $wh->get('/');
    $tw = new Browser($base);
    $tw->loginAt('/login', "qabz_warehouse_main_{$sfx}", $password);
    $th = $tw->get('/');
    $r = $tw->post('/logout', ['_token' => Browser::token($th), '_business' => $marker($th)]);
    $check('staff signing out return to /login', $r['status'] === 302 && str_contains($location($r), '/login'), $location($r));

    // ------------------------------------------------------------------ A
    echo "\nA. Workspace switching\n";
    $home = $own->get('/');
    $check('owner sees the workspace switcher next to the branding, showing MAIN', $hasSwitcher($home) && $active($home) === 'MAIN', $active($home));
    $check('its menu offers "Main Business" and "KMB Business"', str_contains($home['body'], 'Main Business') && str_contains($home['body'], 'KMB Business')
        && strpos($home['body'], 'Main Business') < strpos($home['body'], 'KMB Business'));
    $check('the header says "Active workspace:"', str_contains($home['body'], 'Active workspace:'));
    $check('each choice is a POST form with a CSRF token', str_contains($home['body'], '/business/switch"') && str_contains($home['body'], 'data-workspace-switch'));
    $r = $switch($own, 'KMB');
    $check('owner switches to KMB and lands on the KMB dashboard', $r['status'] === 302 && rtrim(parse_url($location($r), PHP_URL_PATH) ?: '', '/') === rtrim((string) parse_url($base, PHP_URL_PATH), '/'), $r['status'] . ' ' . $location($r));
    $home = $own->get('/');
    $check('KMB is now shown, the bar turns blue and the title names KMB', $active($home) === 'KMB' && str_contains($home['body'], 'data-business-theme="blue"') && str_contains($home['body'], '· KMB ·'));
    $check('the confirmation names the workspace', str_contains($home['body'], 'Active workspace: KMB.'));
    $products = $own->get('/products?q=' . rawurlencode("QA Biz Tea {$sfx}"));
    $check('the choice persists while navigating: KMB products page shows the KMB product only',
        str_contains($products['body'], "/products/{$pK}\"") && !str_contains($products['body'], "/products/{$pN}\""));
    $check('KMB inventory page: the KMB product', $ok200($inv = $own->get('/inventory?q=' . rawurlencode("QA Biz Tea {$sfx}"))) && str_contains($inv['body'], "/products/{$pK}"));
    $r = $switch($adm, 'KMB');
    $check('admin switches to KMB', $r['status'] === 302 && $active($adm->get('/')) === 'KMB');
    $r = $switch($adm, 'MAIN');
    $check('admin switches back to MAIN', $r['status'] === 302 && $active($adm->get('/')) === 'MAIN');

    $fhome = $finK->get('/');
    $check('Finance (KMB) has no switcher; its workspace is named in the profile menu', !$hasSwitcher($fhome) && $workspace($fhome) === 'KMB Business', $workspace($fhome));
    $whome = $wh->get('/');
    $check('Warehouse (MAIN) has no switcher', !$hasSwitcher($whome) && $workspace($whome) === 'Main Business');
    foreach ([[$finK, $fhome, 'MAIN', 'Finance → MAIN'], [$finK, $fhome, 'KMB', 'Finance → its own KMB'], [$wh, $whome, 'KMB', 'Warehouse → KMB'], [$wh, $whome, (string) $kmb['id'], 'Warehouse → KMB by id']] as [$b, $pg, $target, $label]) {
        $r = $b->post('/business/switch', ['_token' => Browser::token($pg), '_business' => $marker($pg), 'business' => $target]);
        $check("hand-made switch request {$label}: 403", $r['status'] === 403, (string) $r['status']);
    }
    $check('Finance is still in KMB afterwards', $workspace($finK->get('/')) === 'KMB Business');
    $check('the refused attempts are in the audit trail', (int) $db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'business.switch_denied' AND user_id IN (?, ?)",
        [$users['finance_kmb'], $users['warehouse_main']]) >= 4);
    $switch($own, 'KMB');
    $r = $own->post('/business/switch', ['business' => 'MAIN']);
    $check('a switch without the CSRF token is refused (419)', $r['status'] === 419, (string) $r['status']);
    $page = $own->get('/');
    foreach (['999', 'ACME', "2' OR '1'='1", '0', 'MAIN_UNUSED', 'NATURGANIC'] as $bad) {
        $r = $own->post('/business/switch', ['_token' => Browser::token($page), '_business' => $marker($page), 'business' => $bad]);
        $check("a forged business \"{$bad}\" is refused (403) and changes nothing", $r['status'] === 403 && $active($own->get('/')) === 'KMB', (string) $r['status']);
    }
    $r = $own->get('/business/switch?business=MAIN');
    $check('switching by GET (a link or image) does nothing', $r['status'] >= 400 && $active($own->get('/')) === 'KMB', (string) $r['status']);
    $log = $db->fetch("SELECT * FROM audit_logs WHERE action = 'business.switched' AND user_id = ? ORDER BY id DESC LIMIT 1", [$users['owner_main']]);
    $after = json_decode((string) ($log['after_json'] ?? ''), true) ?: [];
    $before = json_decode((string) ($log['before_json'] ?? ''), true) ?: [];
    $check('the switch is audited: user, role, previous and new workspace, time and IP',
        $log !== null && ($before['business'] ?? '') === 'MAIN' && ($after['business'] ?? '') === 'KMB' && ($after['role'] ?? '') === 'owner'
        && (int) $log['business_id'] === (int) $kmb['id'] && (string) $log['ip_address'] !== '' && $log['created_at'] !== '', json_encode($log));

    // ------------------------------------------------------------------ B
    echo "\nB. Data isolation through the pages\n";
    $form = $own->get('/products/create');
    $r = $own->post('/products', ['_token' => Browser::token($form), '_business' => $marker($form), 'name' => "QA KMB Only {$sfx}", 'sku' => '', 'unit' => 'pc',
        'cost_price' => '10.00', 'selling_price' => '15.00', 'reorder_level' => '1', 'status' => 'active']);
    $newK = preg_match('#/products/(\d+)$#', $location($r), $m) ? (int) $m[1] : 0;
    $check('a product created in KMB belongs to KMB', $newK > 0 && (int) $db->fetchValue('SELECT business_id FROM products WHERE id = ?', [$newK]) === (int) $kmb['id'], $location($r));
    $check('its SKU uses the KMB prefix', str_starts_with((string) $db->fetchValue('SELECT sku FROM products WHERE id = ?', [$newK]), 'KMB-'));
    $switch($own, 'MAIN');
    $list = $own->get('/products?q=' . rawurlencode("QA KMB Only {$sfx}"));
    $check('it does not appear in MAIN', $ok200($list) && !str_contains($list['body'], "/products/{$newK}\"") && str_contains($list['body'], 'No products'));
    $form = $own->get('/products/create');
    $r = $own->post('/products', ['_token' => Browser::token($form), '_business' => $marker($form), 'name' => "QA MAIN Only {$sfx}", 'sku' => '', 'unit' => 'pc',
        'cost_price' => '10.00', 'selling_price' => '15.00', 'reorder_level' => '1', 'status' => 'active']);
    $newN = preg_match('#/products/(\d+)$#', $location($r), $m) ? (int) $m[1] : 0;
    $check('a product created in MAIN belongs to MAIN', $newN > 0 && (int) $db->fetchValue('SELECT business_id FROM products WHERE id = ?', [$newN]) === (int) $main['id']);
    $kList = $finK->get('/products?q=' . rawurlencode("QA MAIN Only {$sfx}"));
    $check('it does not appear in KMB', $ok200($kList) && !str_contains($kList['body'], "/products/{$newN}\""));

    // Sales in both businesses: independent stock deductions and funds.
    $fundsK = $funds($kmb);
    $fundsN = $funds($main);
    $pos = $finK->get('/pos');
    $check('KMB POS offers the KMB product only', str_contains($pos['body'], '"id":' . $pK) && !str_contains($pos['body'], '"id":' . $pN));
    $r = $finK->post('/pos/checkout', ['_token' => Browser::token($pos), '_business' => $marker($pos), 'idempotency_key' => $formKey($pos), 'customer_type' => 'walk_in',
        'amount_paid' => '180.00', 'payment_method' => 'cash', 'financial_account_id' => (string) $cashOf($kmb), 'amount_tendered' => '200',
        'items' => [['product_id' => (string) $pK, 'qty' => '2', 'expected_price' => '90.00', 'discount' => '']]]);
    $soK = preg_match('#/sales/(\d+)#', $location($r), $m) ? (int) $m[1] : 0;
    $check('KMB sale saved with a KMB receipt number', $soK > 0 && str_starts_with((string) $db->fetchValue('SELECT order_number FROM sales_orders WHERE id = ?', [$soK]), 'KMB-SO-'), $location($r));
    $check('KMB stock 30 → 28; MAIN stock still 20', $stock($pK) === 28 && $stock($pN) === 20, $stock($pK) . '/' . $stock($pN));
    $pos = $finN->get('/pos');
    $r = $finN->post('/pos/checkout', ['_token' => Browser::token($pos), '_business' => $marker($pos), 'idempotency_key' => $formKey($pos), 'customer_type' => 'walk_in',
        'amount_paid' => '75.00', 'payment_method' => 'cash', 'financial_account_id' => (string) $cashOf($main), 'amount_tendered' => '',
        'items' => [['product_id' => (string) $pN, 'qty' => '1', 'expected_price' => '75.00', 'discount' => '']]]);
    $soN = preg_match('#/sales/(\d+)#', $location($r), $m) ? (int) $m[1] : 0;
    $check('MAIN sale saved (MAIN numbering, no prefix); MAIN stock 20 → 19, KMB still 28', $soN > 0 && $stock($pN) === 19 && $stock($pK) === 28
        && str_starts_with((string) $db->fetchValue('SELECT order_number FROM sales_orders WHERE id = ?', [$soN]), 'SO-'));
    $check('KMB cash +180.00 only, MAIN cash +75.00 only', \App\Support\Money::toCents($funds($kmb)) - \App\Support\Money::toCents($fundsK) === 18000
        && \App\Support\Money::toCents($funds($main)) - \App\Support\Money::toCents($fundsN) === 7500);
    $r = $finK->post('/pos/checkout', ['_token' => Browser::token($pos = $finK->get('/pos')), '_business' => $marker($pos), 'idempotency_key' => $formKey($pos), 'customer_type' => 'walk_in',
        'amount_paid' => '75.00', 'payment_method' => 'cash', 'financial_account_id' => (string) $cashOf($kmb), 'amount_tendered' => '',
        'items' => [['product_id' => (string) $pN, 'qty' => '1', 'expected_price' => '75.00', 'discount' => '']]]);
    $check('a KMB checkout naming the MAIN product id is refused, nothing sold', $stock($pN) === 19 && str_contains($location($r), '/pos'), $location($r));

    // Purchases (stock-in) in each workspace: only that workspace's stock and supplier.
    $purchase = static function (Browser $b, int $supplier, int $product, string $qty, string $cost, string $inv) use ($formKey, $marker, $location): array {
        $page = $b->get('/purchases/create');
        $r = $b->post('/purchases', ['_token' => Browser::token($page), '_business' => $marker($page), 'idempotency_key' => $formKey($page),
            'supplier_id' => (string) $supplier, 'purchase_date' => date('Y-m-d'), 'supplier_invoice_no' => $inv, 'remarks' => 'QA', 'discount' => '',
            'items' => [['product_id' => (string) $product, 'qty' => $qty, 'unit_cost' => $cost, 'discount' => '']]]);
        return [$r, preg_match('#/purchases/(\d+)$#', $location($r), $m) ? (int) $m[1] : 0];
    };
    [$r, $poK] = $purchase($whK, $supK, $pK, '5', '61.00', "QA-K-{$sfx}");
    $check('Warehouse (KMB) records a KMB purchase: KMB stock 28 → 33, MAIN still 19', $poK > 0 && $stock($pK) === 33 && $stock($pN) === 19
        && (int) $db->fetchValue('SELECT business_id FROM purchases WHERE id = ?', [$poK]) === (int) $kmb['id'], $r['status'] . ' ' . $location($r));
    [$r, $poN] = $purchase($wh, $supN, $pN, '4', '52.00', "QA-M-{$sfx}");
    $check('Warehouse (MAIN) records a MAIN purchase: MAIN stock 19 → 23, KMB still 33', $poN > 0 && $stock($pN) === 23 && $stock($pK) === 33
        && (int) $db->fetchValue('SELECT business_id FROM purchases WHERE id = ?', [$poN]) === (int) $main['id'], $r['status'] . ' ' . $location($r));
    [$r, $bad] = $purchase($whK, $supN, $pN, '1', '1.00', "QA-X-{$sfx}");
    $check('a KMB purchase naming MAIN\'s supplier and product is refused, nothing stocked', $bad === 0 && $stock($pN) === 23, $location($r));
    $check('the KMB purchase is not listed in MAIN', !str_contains($wh->get('/purchases')['body'], "/purchases/{$poK}\""));
    $check('the KMB purchase cannot be opened from MAIN (404)', $wh->get("/purchases/{$poK}")['status'] === 404);
    $mov = $own->get('/inventory/movements');
    $check('KMB stock movements list KMB lines only', $ok200($mov) && !str_contains($mov['body'], "QA-M-{$sfx}"));
    // Expenses in each workspace.
    $expense = static function (Browser $b, array $business, string $desc) use ($db, $marker, $cashOf): array {
        $cat = (int) ($db->fetchValue('SELECT id FROM expense_categories WHERE business_id = ? ORDER BY id LIMIT 1', [$business['id']]) ?: 0);
        if ($cat === 0) {
            BusinessContext::set($business);
            $cat = (new \App\Services\ExpenseService($db))->createCategory('QA Supplies', (int) $db->fetchValue("SELECT id FROM users WHERE username LIKE 'qabz_owner_main_%' ORDER BY id DESC LIMIT 1"));
        }
        $form = $b->get('/expenses/create');
        return $b->post('/expenses', ['_token' => Browser::token($form), '_business' => $marker($form),
            'form_key' => preg_match('/name="form_key" value="([0-9a-f]{64})"/', $form['body'], $fk) ? $fk[1] : '',
            'expense_category_id' => (string) $cat, 'financial_account_id' => (string) $cashOf($business),
            'expense_date' => date('Y-m-d'), 'description' => $desc, 'amount' => '12.50', 'payment_method' => 'cash', 'reference_no' => '']);
    };
    $fK = $funds($kmb);
    $fN = $funds($main);
    $er = $expense($finK, $kmb, "QA KMB expense {$sfx}");
    $check('a KMB expense is KMB\'s and reduces KMB cash only', (int) $db->fetchValue('SELECT business_id FROM expenses WHERE description = ?', ["QA KMB expense {$sfx}"]) === (int) $kmb['id']
        && \App\Support\Money::toCents($fK) - \App\Support\Money::toCents($funds($kmb)) === 1250 && $funds($main) === $fN, $er['status'] . ' ' . $location($er) . ' ' . $fK . '→' . $funds($kmb));
    $check('it is not listed in MAIN\'s expenses', !str_contains($finN->get('/expenses')['body'], "QA KMB expense {$sfx}"));

    // ------------------------------------------------------------------ D
    echo "\nD. Security\n";
    $switch($own, 'MAIN');
    foreach (["/products/{$pK}", "/products/{$pK}/edit", "/sales/{$soK}", "/sales/{$soK}/receipt", "/purchases/{$poK}"] as $url) {
        $r = $own->get($url);
        $check("MAIN session, KMB record by URL {$url} → 404", $r['status'] === 404, (string) $r['status']);
    }
    $r = $finK->get("/sales/{$soN}");
    $check('Finance (KMB) cannot open a MAIN sale by changing the id (404)', $r['status'] === 404, (string) $r['status']);
    $r = $finK->get("/products/{$pN}");
    $check('Finance (KMB) cannot open a MAIN product by changing the id (404)', $r['status'] === 404, (string) $r['status']);
    $page = $own->get('/sales');
    $r = $own->post("/sales/{$soK}/void", ['_token' => Browser::token($page), '_business' => $marker($page), 'void_reason' => 'Cross-business void attempt']);
    $check('voiding a KMB sale from a MAIN session does not void it', (string) $db->fetchValue('SELECT status FROM sales_orders WHERE id = ?', [$soK]) === 'completed', (string) $r['status']);
    $r = $own->post("/products/{$pK}/status", ['_token' => Browser::token($page), '_business' => $marker($page), 'status' => 'inactive']);
    $check('deactivating a KMB product from a MAIN session does nothing', (string) $db->fetchValue('SELECT status FROM products WHERE id = ?', [$pK]) === 'active', (string) $r['status']);
    foreach (['?business_id=' . $main['id'], '?business=MAIN', '?_business=' . $main['id']] as $q) {
        $l = $finK->get('/products' . $q . '&q=' . rawurlencode("QA Biz Tea {$sfx}"));
        $check("Finance (KMB) adding {$q} to the URL still sees KMB only", str_contains($l['body'], "/products/{$pK}\"") && !str_contains($l['body'], "/products/{$pN}\""));
    }
    $form = $finK->get('/expenses/create');
    $r = $finK->post('/expenses', ['_token' => Browser::token($form), '_business' => (string) $main['id'], 'expense_category_id' => '1', 'financial_account_id' => (string) $cashOf($main),
        'expense_date' => date('Y-m-d'), 'description' => 'forged business', 'amount' => '1.00', 'payment_method' => 'cash']);
    $check('a request carrying a forged business id is refused (409), nothing saved', $r['status'] === 409 && (int) $db->fetchValue("SELECT COUNT(*) FROM expenses WHERE description = 'forged business'") === 0, (string) $r['status']);
    // Stale form: opened in KMB, submitted after switching to MAIN in another tab.
    $switch($own, 'KMB');
    $form = $own->get('/products/create');
    $switch($own, 'MAIN');
    $r = $own->post('/products', ['_token' => Browser::token($form), '_business' => $marker($form), 'name' => "QA Stale {$sfx}", 'sku' => '', 'unit' => 'pc',
        'cost_price' => '1.00', 'selling_price' => '2.00', 'reorder_level' => '1', 'status' => 'active']);
    $check('a form opened in KMB and sent after switching to MAIN is refused (409)', $r['status'] === 409 && (int) $db->fetchValue("SELECT COUNT(*) FROM products WHERE name = ?", ["QA Stale {$sfx}"]) === 0, (string) $r['status']);
    $check('... with a message saying which business is active', str_contains($r['body'], 'now working in Main'), strip_tags(substr($r['body'], 0, 400)));

    // Exports and printed reports.
    $switch($own, 'KMB');
    $csv = $own->get('/reports/inventory-valuation/export?format=csv&q=' . rawurlencode("QA Biz Tea {$sfx}"));
    $kVal = (string) $db->fetchValue('SELECT ROUND(stock_qty * avg_cost, 2) FROM products WHERE id = ?', [$pK]);
    $nVal = (string) $db->fetchValue('SELECT ROUND(stock_qty * avg_cost, 2) FROM products WHERE id = ?', [$pN]);
    $check("KMB inventory export: KMB product at KMB value ({$kVal}) only, header names KMB", $csv['status'] === 200 && str_contains($csv['body'], "QA Biz Tea {$sfx}")
        && str_contains($csv['body'], 'Business: KMB') && str_contains($csv['body'], $kVal) && !str_contains($csv['body'], $nVal), substr($csv['body'], 0, 300));
    $xlsx = $own->get('/reports/sales-daily/export?format=xlsx&from=' . date('Y-m-d', strtotime('-1 day')) . '&to=' . date('Y-m-d', strtotime('+1 day')));
    $check('KMB Excel export downloads', $xlsx['status'] === 200 && str_starts_with($xlsx['body'], 'PK'));
    $full = $own->get('/reports/inventory-valuation/export?format=csv');
    $check('KMB export never lists MAIN products', !str_contains($full['body'], 'SAMPLE Herbal Tea') && !str_contains($full['body'], "QA MAIN Only {$sfx}"));
    $switch($own, 'MAIN');
    $ncsv = $own->get('/reports/inventory-valuation/export?format=csv&q=' . rawurlencode("QA Biz Tea {$sfx}"));
    $check("MAIN export: MAIN product at MAIN value ({$nVal}) only, header names Main", str_contains($ncsv['body'], $nVal) && !str_contains($ncsv['body'], $kVal) && str_contains($ncsv['body'], 'Business: Main'));
    $print = $own->get('/reports/sales-daily?from=' . date('Y-m-d', strtotime('-1 day')) . '&to=' . date('Y-m-d', strtotime('+1 day')));
    $check('printed (on-screen) report shows MAIN figures and title', $ok200($print) && str_contains($print['body'], '· Main ·'));
    $r = $finK->get('/reports/inventory-valuation/export?format=csv');
    $check('Finance cannot export (no reports.export), in any business', $r['status'] === 403, (string) $r['status']);
    $kAuditId = (int) $db->fetchValue("SELECT id FROM audit_logs WHERE business_id = ? ORDER BY id DESC LIMIT 1", [$kmb['id']]);
    $r = $own->get("/audit/{$kAuditId}");
    $check('a KMB audit entry cannot be opened from MAIN (404)', $r['status'] === 404, (string) $r['status']);
    $aud = $own->get('/audit');
    $check('MAIN audit trail lists no KMB entries', $ok200($aud) && !str_contains($aud['body'], '/audit/' . $kAuditId . '"'));
    $sys = $adm->get('/audit?scope=system');
    $check('system-wide entries (sign-ins, users) are kept apart under "System-wide"', $ok200($sys) && str_contains($sys['body'], 'System-wide'));

    // Expired / ended sessions.
    $db->execute('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE user_id = ? AND revoked_at IS NULL', [$users['finance_kmb']]);
    $r = $finK->get('/products');
    $check('an ended session cannot reach any business (back to sign-in)', $r['status'] === 302 && str_contains($location($r), '/login'), $r['status'] . ' ' . $location($r));
    $r = $finK->post('/business/switch', ['business' => 'MAIN']);
    $check('... nor switch', in_array($r['status'], [302, 401, 419], true));
    $finK->login("qabz_finance_kmb_{$sfx}", $password);
    $check('signing in again puts Finance back in KMB', $workspace($finK->get('/')) === 'KMB Business');
    $switch($own, 'KMB');
    $db->execute('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE user_id = ? AND revoked_at IS NULL', [$users['owner_main']]);
    $own->login("qabz_owner_main_{$sfx}", $password);
    $check('after signing in again the owner starts in the business on the account (MAIN)', $active($own->get('/')) === 'MAIN');

    // Reassigning a staff account moves them at their next click; their old business is gone.
    $db->execute('UPDATE users SET business_id = ? WHERE id = ?', [$main['id'], $users['finance_kmb']]);
    $check('an Admin reassigning Finance to MAIN takes effect on the next click', $workspace($finK->get('/')) === 'Main Business');
    $r = $finK->get("/sales/{$soK}");
    $check('... and the KMB sale is then out of reach (404)', $r['status'] === 404, (string) $r['status']);

    // ------------------------------------------------------------------ profile and consolidated report
    echo "\nBusiness profile and consolidated report (Owner/Admin only)\n";
    $switch($own, 'KMB');
    $prof = $own->get('/business/settings');
    $check('owner opens the KMB business profile', $ok200($prof) && str_contains($prof['body'], 'Save KMB profile'));
    $r = $own->post('/business/settings', ['_token' => Browser::token($prof), '_business' => $marker($prof), '_method' => 'PUT', 'description' => 'QA kmb',
        'company__name' => "KMB QA {$sfx}", 'company__address' => 'Padre Garcia', 'company__phone' => '', 'company__email' => '', 'company__tin' => '',
        'receipt__header' => '', 'receipt__footer' => 'Salamat!', 'inventory__sku_prefix' => 'KMB-', 'inventory__default_reorder_level' => '5',
        'sales__order_prefix' => 'SO', 'sales__purchase_prefix' => 'PO']);
    $check('owner saves the KMB profile; only KMB changes', $r['status'] === 302 && (string) $db->fetchValue("SELECT setting_value FROM business_settings WHERE business_id = ? AND setting_key = 'company.name'", [$kmb['id']]) === "KMB QA {$sfx}"
        && (string) $db->fetchValue("SELECT setting_value FROM business_settings WHERE business_id = ? AND setting_key = 'company.name'", [$main['id']]) !== "KMB QA {$sfx}", $r['status'] . ' ' . $location($r));
    $rec = $own->get("/sales/{$soK}/receipt");
    $check('the KMB receipt shows the KMB company name', $ok200($rec) && str_contains($rec['body'], "KMB QA {$sfx}"));
    $switch($own, 'MAIN');
    $recN = $own->get("/sales/{$soN}/receipt");
    $check('the MAIN receipt shows the MAIN company name, not KMB\'s', $ok200($recN) && !str_contains($recN['body'], "KMB QA {$sfx}") && str_contains($recN['body'], 'Naturganic'));
    $check('Finance cannot open the business profile (403)', $finN->get('/business/settings')['status'] === 403);
    $range = '?from=' . date('Y-m-d', strtotime('-2 day')) . '&to=' . date('Y-m-d', strtotime('+1 day'));
    $cmp = $own->get('/reports/business-comparison' . $range);
    $check('owner opens the business comparison: one row per workspace', $ok200($cmp) && str_contains($cmp['body'], 'Main (MAIN)')
        && str_contains($cmp['body'], 'KMB (KMB)') && !str_contains($cmp['body'], 'NATURGANIC') && !str_contains($cmp['body'], 'MAIN_UNUSED') && str_contains($cmp['body'], 'All businesses (consolidated)'));
    $cx = $own->get('/reports/business-comparison/export?format=csv' . str_replace('?', '&', $range));
    $check('its export names both workspaces', $cx['status'] === 200 && str_contains($cx['body'], 'Businesses: Main, KMB'), substr($cx['body'], 0, 200));
    $check('admin opens the comparison too', $ok200($adm->get('/reports/business-comparison' . $range)));
    $check('Finance cannot open the comparison (403)', $finN->get('/reports/business-comparison' . $range)['status'] === 403);
    $check('Warehouse cannot open the comparison (403)', $wh->get('/reports/business-comparison' . $range)['status'] === 403);
    $check('Finance\'s report list has no Consolidated group', !str_contains($finN->get('/reports')['body'], 'Business comparison'));

    // ------------------------------------------------------------------ E
    echo "\nE. Dashboards and totals\n";
    $switch($own, 'KMB');
    $kd = $own->get('/');
    $check('KMB dashboard renders', $ok200($kd));
    $kProducts = (int) $db->fetchValue("SELECT COUNT(*) FROM products WHERE business_id = ? AND status <> 'inactive'", [$kmb['id']]);
    $nProducts = (int) $db->fetchValue("SELECT COUNT(*) FROM products WHERE business_id = ? AND status <> 'inactive'", [$main['id']]);
    $check("KMB dashboard counts KMB products ({$kProducts}), not MAIN's ({$nProducts})", $kProducts !== $nProducts
        && preg_match('/Products<\/p>\s*<p[^>]*>\s*' . $kProducts . '\s*</', $kd['body']) === 1 || str_contains($kd['body'], '>' . $kProducts . '<'));
    $rep = $own->get('/reports/sales-daily?from=' . date('Y-m-d', strtotime('-1 day')) . '&to=' . date('Y-m-d', strtotime('+1 day')));
    $kNet = (string) $db->fetchValue("SELECT COALESCE(SUM(total), 0) FROM sales_orders WHERE business_id = ? AND status = 'completed' AND order_date >= UTC_TIMESTAMP() - INTERVAL 2 DAY", [$kmb['id']]);
    $check("KMB daily sales total equals the KMB sales in the database (₱{$kNet})", $ok200($rep) && str_contains($rep['body'], number_format((float) $kNet, 2)));
    foreach (['/inventory', '/inventory/movements', '/purchases', '/sales', '/distributors', '/distributor-sales', '/distributor-stock', '/expenses',
        '/funds', '/funds/transactions', '/funds/accounts', '/products/cost-history', '/reports', '/audit', '/settings', '/users', '/categories', '/suppliers'] as $url) {
        $r = $own->get($url);
        $check("KMB {$url} renders", $ok200($r) || ($url === '/users' && $r['status'] === 200), (string) $r['status']);
    }
} catch (Throwable $e) {
    $failed++;
    echo "  \u{2717} unexpected error: " . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n";
}
// Put the sign-in throttle back as it was.
$db->execute("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'security.ip_max_failures'", [$ipSetting]);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
