<?php

declare(strict_types=1);

/*
 * End-to-end Excel import over real HTTP: Warehouse imports suppliers and
 * products from files it made, Owner records opening stock and expenses,
 * the business workbook is recognised as already registered, re-imports
 * are skipped, and every step lands in the history and the audit trail.
 *
 *   php tests/http/import_flow.php http://localhost/naturganic-pos/public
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
use App\Services\FinanceService;
use App\Support\Spreadsheet\XlsxWriter;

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
$follow = static function (Browser $b, array $r) use ($base): array {
    $to = $r['headers']['location'][0] ?? '';
    if ($to !== '' && !str_starts_with($to, 'http')) {
        $to = 'http://' . (parse_url($base, PHP_URL_HOST) ?: 'localhost') . $to;
    }
    return $b->get($to);
};

$db = Database::instance();
$sfx = bin2hex(random_bytes(3));
$password = 'Qa-Imp-2026-' . $sfx;
$users = [];
foreach (['owner', 'warehouse'] as $role) {
    $users[$role] = $db->insert('users', [
        'role_id' => (int) $db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
        'username' => "qai_{$role}_{$sfx}", 'email' => "qai_{$role}_{$sfx}@qa.invalid", 'full_name' => 'QA ' . ucfirst($role),
        'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 0,
    ]);
}
$ipSetting = $db->fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'security.ip_max_failures'");
$db->execute("UPDATE system_settings SET setting_value = '1000' WHERE setting_key = 'security.ip_max_failures'");
$tmp = [];
$csv = static function (array $rows) use (&$tmp): string {
    $f = tempnam(sys_get_temp_dir(), 'qai');
    $h = fopen($f, 'w');
    foreach ($rows as $r) {
        fputcsv($h, $r, ',', '"', '');
    }
    fclose($h);
    return $tmp[] = $f;
};
$xlsx = static function (array $rows) use (&$tmp): string {
    $w = new XlsxWriter();
    $w->addSheet('Sheet1', array_map(static fn ($r) => array_map(static fn ($v) => [$v, 'text'], $r), $rows));
    $f = tempnam(sys_get_temp_dir(), 'qai');
    file_put_contents($f, $w->toString());
    return $tmp[] = $f;
};

/** Upload → accept the suggested columns (plus extra fields) → preview page. */
$run = static function (Browser $b, string $type, string $file, string $name, array $extra = []) use ($follow, $db): array {
    $form = $b->get('/imports/new?type=' . $type);
    $mime = str_ends_with($name, '.csv') ? 'text/csv' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    $r = $b->postFiles('/imports', ['_token' => Browser::token($form), 'type' => $type], ['file' => [$file, $name, $mime]]);
    $map = $follow($b, $r);
    $id = (int) $db->fetchValue('SELECT MAX(id) FROM import_batches');
    preg_match('/name="sheet" value="([^"]*)"/', $map['body'], $sh);
    preg_match('/name="header_row" value="(\d+)"/', $map['body'], $hr);
    $fields = ['_token' => Browser::token($map), 'sheet' => html_entity_decode($sh[1] ?? ''), 'header_row' => $hr[1] ?? '1'] + $extra;
    preg_match_all('/<select[^>]*name="map\[(\w+)\]"[^>]*>.*?<\/select>/s', $map['body'], $sel, PREG_SET_ORDER);
    foreach ($sel as $sm) {
        preg_match('/<option value="(\d*)" selected/', $sm[0], $o);
        $fields['map[' . $sm[1] . ']'] = $o[1] ?? '';
    }
    return [$id, $follow($b, $b->post('/imports/' . $id . '/map', $fields))];
};
$confirm = static fn (Browser $b, int $id, array $preview) => $follow($b, $b->post('/imports/' . $id . '/confirm', ['_token' => Browser::token($preview), 'confirmed' => '1']));

echo "Excel import flow against {$base} (database {$dbName})\n";
try {
    $wh = new Browser($base);
    $wh->login("qai_warehouse_{$sfx}", $password);
    $own = new Browser($base);
    $own->login("qai_owner_{$sfx}", $password, '/', 'owner');

    echo "\nWarehouse: suppliers and products\n";
    [$id, $pv] = $run($wh, 'suppliers', $csv([['Supplier', 'Contact person', 'Phone'], ["QA Herb Farm {$sfx}", 'Ana', '0917 555 0101']]), 'suppliers.csv');
    $done = $confirm($wh, $id, $pv);
    $check('supplier imported', str_contains($done['body'], '1 added') && (int) $db->fetchValue('SELECT COUNT(*) FROM suppliers WHERE name = ?', ["QA Herb Farm {$sfx}"]) === 1);
    [$id, $pv] = $run($wh, 'products', $xlsx([['Name', 'SKU', 'Unit', 'Cost price', 'Retail price', 'Supplier', 'Category'],
        ["QA Moringa {$sfx}", "QAM-{$sfx}", 'bottle', '120', '199', "QA Herb Farm {$sfx}", "QA Herbs {$sfx}"],
        ["QA Neem {$sfx}", '', 'bar', 'x', '50', '', ''],
        ['WAKOUCHA BLACK TEA', '', '', '', '', '', '']]), 'products.xlsx', ['activate' => '1']);
    $check('preview: 1 new, 1 error, 1 duplicate (a workbook product)', str_contains($pv['body'], 'is not a number') && substr_count($pv['body'], 'Duplicate, skip') === 1);
    $done = $confirm($wh, $id, $pv);
    $p = $db->fetch('SELECT * FROM products WHERE sku = ?', [strtoupper("QAM-{$sfx}")]);
    $check('product created active with prices, supplier and a new category', $p !== null && $p['status'] === 'active' && $p['cost_price'] === '120.00' && $p['supplier_id'] !== null && $p['category_id'] !== null);
    $check('result page: 1 added, 1 skipped, 1 error', str_contains($done['body'], '1 added, 0 updated, 1 skipped, 1 with errors'));
    $check('warehouse can open the result of its own import', $wh->get('/imports/' . $id)['status'] === 200);

    echo "\nOwner: opening stock and expenses\n";
    [$id, $pv] = $run($own, 'opening_stock', $csv([['SKU', 'Qty', 'Unit cost'], ["QAM-{$sfx}", '24', '118.50']]), 'stock.csv');
    $confirm($own, $id, $pv);
    $p = $db->fetch('SELECT stock_qty, avg_cost FROM products WHERE sku = ?', [strtoupper("QAM-{$sfx}")]);
    $check('opening stock: 24 units at 118.50', (int) $p['stock_qty'] === 24 && $p['avg_cost'] === '118.5000');
    $check('warehouse cannot open that import (403)', $wh->get('/imports/' . $id)['status'] === 403);
    $acct = (new FinanceService($db))->createAccount(['name' => "QA Import Till {$sfx}", 'account_type' => 'cash'], $users['owner']);
    $rows = [['Date', 'Category', 'Description', 'Amount'], ['10/5/2026', "QA Utilities {$sfx}", 'Electric bill', '₱1,250.00'], ['2026-10-06', "QA Utilities {$sfx}", 'Water bill', '300']];
    [$id, $pv] = $run($own, 'expenses', $csv($rows), 'expenses.csv', ['financial_account_id' => (string) $acct]);
    $confirm($own, $id, $pv);
    $bal = (string) $db->fetchValue("SELECT SUM(IF(direction = 'in', amount, -amount)) FROM funds_transactions WHERE financial_account_id = ?", [$acct]);
    $check('two expenses taken from the chosen account (-1,550.00)', number_format((float) $bal, 2, '.', '') === '-1550.00', $bal);
    [$id, $pv] = $run($own, 'expenses', $csv($rows), 'expenses-again.csv', ['financial_account_id' => (string) $acct]);
    $check('the same expenses again: both duplicates, nothing to confirm', substr_count($pv['body'], 'Duplicate, skip') === 2 && !str_contains($pv['body'], 'name="confirmed" id="confirmed"'));

    echo "\nThe business workbook\n";
    $wb = dirname(__DIR__) . '/fixtures/NATURGANIC_CORPO_SALESofficial_5.xlsx';
    [$id, $pv] = $run($own, 'distributors', $wb, 'NATURGANIC_CORPO_SALESofficial_5.xlsx');
    $check('distributors from REGISTER THE ITEM: the 4 registered ones are duplicates', substr_count($pv['body'], 'Duplicate, skip') === 4 && str_contains($pv['body'], 'NATURGANIC'));
    $before = (int) $db->fetchValue('SELECT COUNT(*) FROM distributors');
    $confirm($own, $id, $pv);
    $check('…and recorded as skipped, nothing added', (int) $db->fetchValue('SELECT COUNT(*) FROM distributors') === $before
        && (int) $db->fetchValue('SELECT skipped_rows FROM import_batches WHERE id = ?', [$id]) === 4);

    echo "\nHistory and audit\n";
    $hist = $own->get('/imports')['body'];
    $check('history lists every import with its result', substr_count($hist, 'badge-soft-success">Imported') >= 5);
    $check('every import is audited', (int) $db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'import.completed' AND user_id IN (?, ?)", [$users['owner'], $users['warehouse']]) === 5);
} finally {
    $db->execute("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'security.ip_max_failures'", [$ipSetting ?? '20']);
    foreach ($users as $id) {
        try {
            (new AccountService($db))->deactivate($id);
        } catch (Throwable) {
        }
    }
    foreach ($tmp as $f) {
        @unlink($f);
    }
}
echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
