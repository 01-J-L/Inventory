<?php

declare(strict_types=1);

/*
 * Phase 14.1 role testing: every route of the application is requested with
 * a real Warehouse, Finance, Owner and Admin account over HTTP, and the
 * answer is compared with the permission matrix of the brief
 * (config/permissions.php), NOT with what the database currently grants.
 *
 *   php tests/http/role_matrix.php http://localhost/naturganic-pos/public
 *
 * Expected: a role without the permission gets 403; a role with it never
 * gets 403, 404, 405 or 500 (forms posted empty get their validation
 * message instead). Guest-only pages send signed-in users home.
 *
 * It WRITES (empty form posts, a test user, a cancelled import), so it runs
 * only when the database in .env ends in "_qa".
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

App::boot();
restore_exception_handler();

$base = rtrim($argv[1] ?? (string) Config::get('app.url'), '/');
$dbName = (string) Config::get('database.database', '');
if (Config::get('app.env') === 'production' || !str_ends_with($dbName, '_qa')) {
    fwrite(STDERR, "Refused: this script writes data. Point DB_DATABASE at a throwaway copy whose name ends in _qa (now: {$dbName}).\n");
    exit(1);
}

$db = Database::instance();
$sfx = bin2hex(random_bytes(3));
$password = 'Qa-Matrix-2026-' . $sfx;
$roles = ['warehouse', 'finance', 'owner', 'admin'];
$users = [];
foreach (array_merge($roles, ['target']) as $role) {
    $users[$role] = $db->insert('users', [
        'role_id' => (int) $db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role === 'target' ? 'warehouse' : $role]),
        'username' => "qam_{$role}_{$sfx}", 'email' => "qam_{$role}_{$sfx}@qa.invalid", 'full_name' => 'QA Matrix ' . ucfirst($role),
        'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 0,
    ]);
}
$ipSetting = $db->fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'security.ip_max_failures'");
$db->execute("UPDATE system_settings SET setting_value = '1000' WHERE setting_key = 'security.ip_max_failures'");

// The brief's matrix, from config (admin = every permission).
$all = array_keys((array) Config::get('permissions.permissions'));
$matrix = [];
foreach ($roles as $role) {
    $codes = Config::get('permissions.matrix.' . $role);
    $matrix[$role] = $codes === '*' ? $all : (array) $codes;
}

// A real record for every {id} so pages exist.
$first = static fn (string $sql): string => (string) ($db->fetchValue($sql) ?? '0');
$importId = $db->insert('import_batches', ['entity' => 'products', 'file_name' => 'qa-matrix.csv', 'stored_path' => 'imports/none.csv',
    'file_hash' => str_repeat('0', 64), 'status' => 'previewed', 'created_by' => $users['admin'],
    'settings_json' => json_encode(['sheet' => 'CSV', 'header_row' => 1, 'mapping' => ['name' => 0], 'options' => ['duplicates' => 'skip']])]);
$ids = [
    'users' => (string) $users['target'],
    'imports' => (string) $importId,
    'products' => $first('SELECT MIN(id) FROM products'),
    'categories' => $first('SELECT MIN(id) FROM product_categories'),
    'suppliers' => $first('SELECT MIN(id) FROM suppliers'),
    'purchases' => $first('SELECT MIN(id) FROM purchases'),
    'sales' => $first('SELECT MIN(id) FROM sales_orders'),
    'distributors' => $first('SELECT MIN(id) FROM distributors'),
    'funds.transactions' => $first('SELECT MIN(id) FROM funds_transactions'),
    'funds.supplier-deposits' => $first('SELECT MIN(id) FROM supplier_payments WHERE purchase_id IS NULL'),
    'funds.accounts' => $first('SELECT MIN(id) FROM financial_accounts'),
    'expenses.categories' => $first('SELECT MIN(id) FROM expense_categories'),
    'expenses' => $first('SELECT COALESCE(MIN(CASE WHEN attachment_path IS NOT NULL THEN id END), MIN(id)) FROM expenses'),
    'audit' => $first('SELECT MIN(id) FROM audit_logs'),
];
$payment = [
    'purchases' => $first('SELECT MIN(id) FROM supplier_payments'),
    'sales' => $first('SELECT MIN(id) FROM payments'),
    'distributors' => $first('SELECT MIN(id) FROM payments'),
];
$pathFor = static function (string $path) use ($ids, $payment): ?string {
    $seg = explode('/', trim($path, '/'));
    $key = $seg[0];
    if (in_array($key, ['funds', 'expenses'], true) && isset($seg[1]) && !str_starts_with($seg[1], '{')) {
        $key .= '.' . $seg[1];
    }
    $out = preg_replace_callback('/\{(\w+)(?::[^{}]*(?:\{[^}]*\}[^{}]*)*)?\}/', static function ($m) use ($key, $ids, $payment, $seg) {
        return match ($m[1]) {
            'id' => $ids[$key] ?? $ids[$seg[0]] ?? '0',
            'payment' => $payment[$seg[0]] ?? '0',
            'token' => str_repeat('ab', 32),
            'report' => 'sales-daily',
            'role' => 'owner',
            'group' => 'company',
            'type' => 'products',
            'format' => 'csv',
            default => 'x',
        };
    }, $path);
    return str_contains((string) $out, '/0/') || str_ends_with((string) $out, '/0') ? null : $out;
};

$browsers = [];
foreach ($roles as $role) {
    $b = new Browser($base);
    $b->login("qam_{$role}_{$sfx}", $password, '/', Browser::portalFor($role));
    $browsers[$role] = $b;
}
$tokens = array_map(static fn (Browser $b) => Browser::token($b->get('/account')), $browsers);

$public = (array) Config::get('permissions.public_routes');
$guest = (array) Config::get('permissions.guest_routes');
$signedIn = (array) Config::get('permissions.signed_in_routes');
$skip = ['logout' => 'would sign the test browser out'];
$extra = ['permissions.update' => ['permissions' => $matrix['owner']]];   // posting the Owner's own matrix changes nothing
$last = ['imports.cancel', 'permissions.restore', 'users.status', 'users.password', 'users.sign_out'];

$routes = App::router()->routes();
usort($routes, static fn ($a, $b) => (int) in_array($a->getName(), $last, true) <=> (int) in_array($b->getName(), $last, true));
$results = ['ok' => 0, 'bad' => 0, 'skipped' => 0];
$bad = [];
$checkedPairs = 0;
echo "Role matrix against {$base} (database {$dbName}): " . count($routes) . " routes × 4 roles\n";
try {
    foreach ($routes as $route) {
        $name = (string) $route->getName();
        if (in_array($name, $public, true) || isset($skip[$name])) {
            $results['skipped']++;
            continue;
        }
        $path = $pathFor($route->path());
        if ($path === null) {
            $results['skipped']++;
            echo "  - {$name}: no record to test with in this database\n";
            continue;
        }
        $groups = array_map(static fn ($m) => explode(',', substr($m, 11)), array_values(array_filter($route->getMiddleware(), static fn ($m) => str_starts_with($m, 'permission:'))));
        foreach ($route->methods() as $method) {
            if ($method === 'HEAD') {
                continue;
            }
            foreach ($roles as $role) {
                $allowed = true;
                foreach ($groups as $any) {
                    $allowed = $allowed && array_intersect($any, $matrix[$role]) !== [];
                }
                $b = $browsers[$role];
                if ($method === 'GET') {
                    $r = $b->get($path);
                } else {
                    $fields = ['_token' => $tokens[$role]] + ($extra[$name] ?? []);
                    if ($method !== 'POST') {
                        $fields['_method'] = $method;
                    }
                    $r = $b->post($path, $fields);
                }
                $st = $r['status'];
                $checkedPairs++;
                if (in_array($name, $guest, true)) {
                    $ok = $st === 302;   // signed in: sent home
                    $want = '302 (home)';
                } elseif ($allowed || in_array($name, $signedIn, true)) {
                    $ok = !in_array($st, [403, 404, 405, 419, 500], true);
                    $want = 'allowed';
                } else {
                    $ok = $st === 403;
                    $want = '403';
                }
                if ($ok) {
                    $results['ok']++;
                } else {
                    $results['bad']++;
                    $bad[] = sprintf('%-9s %-6s %-40s got %d, expected %s', $role, $method, $path, $st, $want);
                }
            }
        }
    }
    // Hostile input everywhere (Phase 14.3): every route again as Admin, every
    // common field and filter filled with injection and script payloads.
    // Nothing may answer with a server error.
    $payloads = ["' OR '1'='1", '1; DROP TABLE users; --', '"><script>alert(1)</script>', '-1', '99999999999999999999', "\0", '../../../../etc/passwd'];
    $fields = ['q', 'from', 'to', 'status', 'page', 'name', 'sku', 'barcode', 'unit', 'cost_price', 'selling_price', 'reorder_level', 'category_id', 'supplier_id',
        'description', 'qty', 'unit_cost', 'discount', 'amount', 'amount_paid', 'amount_tendered', 'payment_method', 'financial_account_id', 'reference_no', 'reason',
        'remarks', 'customer_type', 'distributor_id', 'customer_name', 'order_discount', 'purchase_date', 'payment_date', 'expense_date', 'txn_date', 'expense_category_id',
        'account_type', 'account_last4', 'type', 'full_name', 'email', 'role', 'username', 'duplicates', 'sheet', 'header_row', 'current_password', 'password', 'password_confirmation'];
    $fuzzErrors = [];
    $fuzzed = 0;
    foreach ($routes as $route) {
        $name = (string) $route->getName();
        if (in_array($name, $public, true) || isset($skip[$name]) || in_array($name, $guest, true) || in_array($name, $last, true)) {
            continue;
        }
        $path = $pathFor($route->path());
        if ($path === null) {
            continue;
        }
        foreach ($route->methods() as $method) {
            if ($method === 'HEAD') {
                continue;
            }
            foreach ($payloads as $pl) {
                $data = array_fill_keys($fields, $pl) + ['items' => [['product_id' => $pl, 'qty' => $pl, 'unit_cost' => $pl, 'expected_price' => $pl, 'discount' => $pl]],
                    'map' => ['name' => $pl], 'permissions' => [$pl]];
                if ($name === 'permissions.update') {
                    $data['permissions'] = $matrix['owner'];
                }
                if ($method === 'GET') {
                    $r = $browsers['admin']->get($path . '?' . http_build_query($data));
                } else {
                    $r = $browsers['admin']->post($path, ['_token' => $tokens['admin']] + ($method !== 'POST' ? ['_method' => $method] : []) + $data);
                }
                $fuzzed++;
                if ($r['status'] >= 500 || preg_match('/SQLSTATE|Stack trace/', $r['body'])) {
                    $fuzzErrors[] = "{$method} {$path} with " . json_encode($pl) . " → {$r['status']}";
                }
            }
        }
    }
} finally {
    $db->execute("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'security.ip_max_failures'", [$ipSetting ?? '20']);
    foreach ($users as $id) {
        try {
            (new AccountService($db))->deactivate($id);
        } catch (Throwable) {
        }
    }
}
foreach ($bad as $line) {
    echo "  \u{2717} {$line}\n";
}
foreach (array_slice($fuzzErrors, 0, 30) as $line) {
    echo "  \u{2717} {$line}\n";
}
printf("%d hostile requests (every route, %d payloads): %d server errors\n", $fuzzed, 7, count($fuzzErrors));
printf("\n%d route × role checks: %d as expected, %d wrong, %d routes skipped\n", $checkedPairs, $results['ok'], $results['bad'], $results['skipped']);
exit($results['bad'] === 0 && $fuzzErrors === [] ? 0 : 1);
