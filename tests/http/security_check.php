<?php

declare(strict_types=1);

/*
 * End-to-end security check over real HTTP (Apache + PHP + MySQL), the way a
 * browser or an attacker would see the site.
 *
 *   php tests/http/security_check.php http://localhost/naturganic-pos/public
 *
 * DEVELOPMENT ONLY. Refused when APP_ENV=production. It creates four accounts
 * named qa_<random> in the database from .env and deactivates them at the end
 * (users are never deleted). During the run the per-network login limit is
 * raised so repeated runs are not blocked; it is restored afterwards.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run from the command line.');
}

require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Services\AccountService;
use App\Services\PasswordResetService;

App::boot();
restore_exception_handler();

$base = rtrim($argv[1] ?? (string) Config::get('app.url'), '/');
if (Config::get('app.env') === 'production') {
    fwrite(STDERR, "Refused: APP_ENV=production. Run this only against a development copy.\n");
    exit(1);
}
if (!extension_loaded('curl')) {
    fwrite(STDERR, "The PHP curl extension is required (enable extension=curl in php.ini).\n");
    exit(1);
}

require __DIR__ . '/Browser.php';

$passed = 0;
$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "  \u{2713} {$name}\n";
    } else {
        $failed++;
        echo "  \u{2717} {$name}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n";
    }
};
$location = static fn (array $r): string => $r['headers']['location'][0] ?? '';
$followRedirect = static function (Browser $b, array $r): array {
    $to = $r['headers']['location'][0] ?? '';
    if ($to !== '' && !str_starts_with($to, 'http')) {
        $to = 'http://' . (parse_url($GLOBALS['base'], PHP_URL_HOST) ?? 'localhost') . $to;
    }
    return $b->get($to);
};
$redirectsToLogin = static fn (array $r): bool => $r['status'] === 302 && str_contains($location($r), '/login');

$db = Database::instance();
$suffix = bin2hex(random_bytes(3));
$password = 'Qa-Check-2026-' . $suffix;
$financeRole = (int) $db->fetchValue("SELECT id FROM roles WHERE code = 'finance'");
$makeUser = static function (string $username, int $mustChange = 0) use ($db, $financeRole, $password): int {
    return $db->insert('users', [
        'role_id' => $financeRole, 'username' => $username, 'email' => $username . '@qa.invalid',
        'full_name' => 'QA ' . $username, 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'must_change_password' => $mustChange,
    ]);
};
$qaUser = 'qa_' . $suffix;
$qaLock = 'qa_lock_' . $suffix;
$qaUserId = $makeUser($qaUser);
$qaLockId = $makeUser($qaLock, 1);
$makeRoleUser = static function (string $role, string $username) use ($db, $password): int {
    return $db->insert('users', [
        'role_id' => (int) $db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]), 'username' => $username,
        'email' => $username . '@qa.invalid', 'full_name' => 'QA ' . $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 0,
    ]);
};
$qaWh = 'qa_wh_' . $suffix;
$qaOwn = 'qa_own_' . $suffix;
$qaWhId = $makeRoleUser('warehouse', $qaWh);
$qaOwnId = $makeRoleUser('owner', $qaOwn);

$ipSetting = $db->fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'security.ip_max_failures'");
$db->execute("UPDATE system_settings SET setting_value = '1000' WHERE setting_key = 'security.ip_max_failures'");

echo "Security check against {$base}\n";

try {
    // ---------------------------------------------------------------
    echo "\nProtected pages without signing in\n";
    $anon = new Browser($base);
    foreach (['/', '/account', '/account/password'] as $p) {
        $r = $anon->get($p);
        $check("GET {$p} redirects to login", $redirectsToLogin($r), "{$r['status']} " . $location($r));
    }
    $r = $anon->get('/account');
    $check('login link remembers where you were going', str_contains($location($r), 'next=%2Faccount'), $location($r));
    $r = $anon->post('/account/password', ['current_password' => 'x', 'password' => 'y', 'password_confirmation' => 'y']);
    $check('POST to a protected page without token or login is refused', in_array($r['status'], [302, 419], true) && !str_contains($r['body'], 'changed'), (string) $r['status']);

    // ---------------------------------------------------------------
    echo "\nLogin page\n";
    $fresh = new Browser($base);                       // first visit: the session cookie is set here
    $page = $fresh->get('/login');
    $check('login page loads', $page['status'] === 200);
    $cookie = implode(' ', $page['headers']['set-cookie'] ?? []);
    $check('session cookie is HttpOnly', stripos($cookie, 'httponly') !== false, $cookie);
    $check('session cookie is SameSite=Lax', stripos($cookie, 'samesite=lax') !== false, $cookie);
    $check('pages are not cached (Cache-Control: no-store)', str_contains($page['headers']['cache-control'][0] ?? '', 'no-store'));
    $check('clickjacking blocked (X-Frame-Options: DENY)', ($page['headers']['x-frame-options'][0] ?? '') === 'DENY');
    $check('Content-Security-Policy present', isset($page['headers']['content-security-policy']));

    $r = $anon->post('/login', ['identifier' => $qaUser, 'password' => $password]);
    $check('login without CSRF token is refused (419)', $r['status'] === 419, (string) $r['status']);

    $r = $anon->login($qaUser, 'definitely-wrong-1');
    $follow = $anon->get('/login');
    $check('wrong password shows a generic message', str_contains($follow['body'], 'Incorrect username/email or password'));
    $r = $anon->login('no_such_user_' . $suffix, 'definitely-wrong-1');
    $follow2 = $anon->get('/login');
    $check('unknown user shows the same message', str_contains($follow2['body'], 'Incorrect username/email or password'));

    $r = $anon->login("' OR '1'='1' -- {$suffix}", "' OR '1'='1");   // unique per run, so earlier runs never lock it out
    $follow = $anon->get('/login');
    $check('SQL injection in the login form fails like a wrong password', str_contains($follow['body'], 'Incorrect username/email or password') && !str_contains($location($r), '/account'));

    $xss = '"><script>alert(1)</script>';
    $anon->login($xss, 'x-wrong-pass-1');
    $follow = $anon->get('/login');
    $check('typed username is escaped when shown again (XSS)', !str_contains($follow['body'], '<script>alert(1)</script>') && str_contains($follow['body'], '&lt;script&gt;'));

    // ---------------------------------------------------------------
    echo "\nSigning in, session fixation, open redirect\n";
    $b = new Browser($base);
    $b->get('/login');
    $before = $b->sessionCookie();
    $r = $b->login($qaUser, $password, '//evil.example/steal');
    $after = $b->sessionCookie();
    $check('correct password signs in (302)', $r['status'] === 302 && !str_contains($location($r), '/login'), $location($r));
    $check('session ID changes at sign-in (fixation)', $before !== null && $after !== null && $before !== $after);
    $check('?next=//evil.example cannot redirect off-site', !str_contains($location($r), 'evil.example'), $location($r));

    $acct = $b->get('/account');
    $check('account page opens when signed in', $acct['status'] === 200 && str_contains($acct['body'], $qaUser));
    $check('account page shows sign-in history', str_contains($acct['body'], 'Recent sign-in activity') && str_contains($acct['body'], 'Signed in'));
    $r = $b->get('/login');
    $check('signed-in user is sent away from the login page', $r['status'] === 302 && !str_contains($location($r), '/login'));

    $attacker = new Browser($base);
    $attacker->get('/login');
    $attacker->setSessionCookie((string) $before);
    $r = $attacker->get('/account');
    $check('the pre-login session ID grants nothing', $redirectsToLogin($r), (string) $r['status']);

    // ---------------------------------------------------------------
    echo "\nRole-based access (Phase 4)\n";
    $access = $b->get('/account')['body'];
    $levelOf = static function (string $html, string $label): string {
        $cell = preg_quote(htmlspecialchars($label, ENT_QUOTES | ENT_HTML5), '#');
        return preg_match('#data-label="Module">\s*(?:<div class="cell">)?\s*' . $cell . '\s*(?:</div>)?\s*</td>\s*<td[^>]*>\s*(?:<div class="cell">)?\s*<span class="badge[^"]*">([^<]+)<#s', $html, $m) ? $m[1] : '?';
    };
    $check('Finance sees "Create Sales Orders: Full access"', $levelOf($access, 'Create Sales Orders') === 'Full access', $levelOf($access, 'Create Sales Orders'));
    $check('Finance sees "Register / Edit Items: Read-only"', $levelOf($access, 'Register / Edit Items') === 'Read-only', $levelOf($access, 'Register / Edit Items'));
    $check('Finance sees "User Management & System Settings: No access"', $levelOf($access, 'User Management & System Settings') === 'No access', $levelOf($access, 'User Management & System Settings'));
    $db->execute("UPDATE users SET role_id = (SELECT id FROM roles WHERE code = 'warehouse') WHERE id = ?", [$qaUserId]);
    $access = $b->get('/account')['body'];
    $check('a role change applies on the next page load (now Warehouse)', $levelOf($access, 'Create Sales Orders') === 'No access' && $levelOf($access, 'Stock-In / Purchase Entry') === 'Full access');
    $db->execute("UPDATE users SET role_id = ? WHERE id = ?", [$financeRole, $qaUserId]);

    // ---------------------------------------------------------------
    echo "\nDashboard and interface (Phase 5)\n";
    $dash = $b->get('/');
    $check('Finance dashboard shows sales and funds', $dash['status'] === 200 && str_contains($dash['body'], 'Today&apos;s sales') && str_contains($dash['body'], 'Available funds'));
    $check('pages contain no inline scripts (CSP)', !preg_match('#<script(?![^>]*\bsrc=)(?![^>]*type="application/json")[^>]*>#', $dash['body']));
    $check('pages contain no inline style attributes (CSP)', !preg_match('/\sstyle="/', $dash['body']));
    $db->execute("UPDATE users SET role_id = (SELECT id FROM roles WHERE code = 'warehouse') WHERE id = ?", [$qaUserId]);
    $dash = $b->get('/')['body'];
    $visible = strip_tags(str_replace('Amounts in PHP (₱)', '', $dash));
    $check('Warehouse dashboard shows no peso amount anywhere', !str_contains($visible, '₱') && str_contains($dash, 'Units in stock'));
    $check('Warehouse dashboard has no sales, funds or profit widgets', !str_contains($dash, 'Today&apos;s sales') && !str_contains($dash, 'Available funds') && !str_contains($dash, 'Net profit'));
    $db->execute("UPDATE users SET role_id = ? WHERE id = ?", [$financeRole, $qaUserId]);
    foreach (['/assets/vendor/bootstrap-5.3.9/css/bootstrap.min.css', '/assets/vendor/bootstrap-5.3.9/js/bootstrap.bundle.min.js', '/assets/vendor/chartjs-4.6.2/chart.umd.min.js', '/assets/js/app.js', '/assets/css/app.css'] as $asset) {
        $r = $anon->request('GET', $base . $asset);
        $check("{$asset} is served locally", $r['status'] === 200 && strlen($r['body']) > 500, (string) $r['status']);
    }
    $act = $b->get('/account/activity?result=success&q=127');
    $check('sign-in activity page filters and paginates', $act['status'] === 200 && str_contains($act['body'], 'Showing'));

    // ---------------------------------------------------------------
    echo "\nSigning out\n";
    $stolen = $b->sessionCookie();
    $home = $b->get('/');
    $r = $b->post('/logout', []);
    $check('sign-out without CSRF token is refused (419)', $r['status'] === 419);
    $r = $b->post('/logout', ['_token' => Browser::token($home)]);
    $check('sign-out redirects to login', $redirectsToLogin($r));
    $check('account page closed after sign-out', $redirectsToLogin($b->get('/account')));
    $replay = new Browser($base);
    $replay->get('/login');
    $replay->setSessionCookie((string) $stolen);
    $check('a copied session cookie stops working after sign-out', $redirectsToLogin($replay->get('/account')));

    // ---------------------------------------------------------------
    echo "\nDeactivation ends an active session\n";
    $c = new Browser($base);
    $c->login($qaUser, $password);
    $check('signed in again', $c->get('/account')['status'] === 200);
    (new AccountService($db))->deactivate($qaUserId);
    $r = $c->get('/account');
    $check('next request after deactivation is sent to login', $redirectsToLogin($r));
    $c->login($qaUser, $password);
    $check('deactivated account sees the deactivated message', str_contains($c->get('/login')['body'], 'deactivated'));
    (new AccountService($db))->activate($qaUserId);

    // ---------------------------------------------------------------
    echo "\nLockout\n";
    $l = new Browser($base);
    for ($i = 1; $i <= 5; $i++) {
        $l->login($qaLock, "wrong-pass-{$i}-x");
    }
    $page = $l->get('/login');
    $check('5 wrong passwords lock the account', str_contains($page['body'], 'Too many failed attempts'));
    $l->login($qaLock, $password);
    $check('correct password refused while locked', str_contains($l->get('/login')['body'], 'Too many failed attempts'));
    (new AccountService($db))->unlock($qaLockId);

    // ---------------------------------------------------------------
    echo "\nForced password change (one-time password)\n";
    $f = new Browser($base);
    $r = $f->login($qaLock, $password);
    $check('first sign-in goes to change-password', str_contains($location($r), '/account/password'), $location($r));
    $r = $f->get('/');
    $check('other pages are blocked until the password is changed', str_contains($location($r), '/account/password'), $location($r));
    $pw = $f->get('/account/password');
    $newPassword = 'New-Qa-Pass-77-' . $suffix;
    $r = $f->post('/account/password', ['_token' => Browser::token($pw), 'current_password' => $password, 'password' => 'weak', 'password_confirmation' => 'weak']);
    $check('weak new password is refused', str_contains($f->get('/account/password')['body'], 'at least'));
    $pw = $f->get('/account/password');
    $r = $f->post('/account/password', ['_token' => Browser::token($pw), 'current_password' => $password, 'password' => $newPassword, 'password_confirmation' => $newPassword]);
    $check('strong new password accepted', $r['status'] === 302 && str_contains($location($r), '/account'));
    $check('home page opens after the change', $f->get('/')['status'] === 200);

    // ---------------------------------------------------------------
    echo "\nPassword reset link\n";
    $token = (new PasswordResetService($db))->issue($qaLockId, null);
    $g = new Browser($base);
    $page = $g->get('/reset-password/' . $token);
    $check('reset page opens with a valid link', $page['status'] === 200 && str_contains($page['body'], 'Set a new password'));
    $check('reset page is not cached', str_contains($page['headers']['cache-control'][0] ?? '', 'no-store'));
    $final = 'Reset-Qa-Pass-88-' . $suffix;
    $r = $g->post('/reset-password/' . $token, ['_token' => Browser::token($page), 'password' => $final, 'password_confirmation' => $final]);
    $check('reset succeeds and goes to login', $redirectsToLogin($r));
    $check('the link cannot be used twice (410)', $g->get('/reset-password/' . $token)['status'] === 410);
    $check('a made-up link is refused', $g->get('/reset-password/' . str_repeat('ab', 32))['status'] === 410);
    $check('the earlier session was signed out by the reset', $redirectsToLogin($f->get('/account')));
    $r = $g->login($qaLock, $final);
    $check('new password works', $r['status'] === 302 && !str_contains($location($r), '/login'));

    // ---------------------------------------------------------------
    echo "\nForgot password page\n";
    $h = new Browser($base);
    $page = $h->get('/forgot-password');
    $r = $h->post('/forgot-password', ['_token' => Browser::token($page), 'identifier' => 'someone-who-does-not-exist']);
    $msgUnknown = $h->get('/login')['body'];
    $page = $h->get('/forgot-password');
    $h->post('/forgot-password', ['_token' => Browser::token($page), 'identifier' => $qaUser]);
    $msgKnown = $h->get('/login')['body'];
    $check('same answer for existing and unknown accounts', str_contains($msgUnknown, 'request has been recorded') && str_contains($msgKnown, 'request has been recorded'));

    // ---------------------------------------------------------------
    echo "\nCatalogue and inventory pages by role (Phase 6)\n";
    $productId = (int) ($db->fetchValue('SELECT MIN(id) FROM products') ?? 0);
    $pages = ['/products', '/products/create', '/categories', '/suppliers', '/suppliers/create', '/inventory', '/inventory?print=1', '/inventory/movements', '/inventory/adjust'];
    if ($productId > 0) {
        $pages[] = '/products/' . $productId;
        $pages[] = '/products/' . $productId . '/edit';
    }
    $expect = [
        'warehouse' => ['/inventory/adjust' => 403],
        'finance' => ['/products/create' => 403, '/suppliers/create' => 403, '/inventory/adjust' => 403, '/products/' . $productId . '/edit' => 403],
        'owner' => [],
    ];
    $browsers = [];
    foreach (['warehouse' => $qaWh, 'finance' => $qaUser, 'owner' => $qaOwn] as $role => $username) {
        $b = new Browser($base);
        $b->login($username, $password, '/', Browser::portalFor($role));
        $browsers[$role] = $b;
        $bad = [];
        foreach ($pages as $p) {
            $want = $expect[$role][$p] ?? 200;
            $r = $b->get($p);
            if ($r['status'] !== $want) {
                $bad[] = "{$p}={$r['status']}";
            }
        }
        $check("{$role}: every page gives the expected 200 or 403", $bad === [], implode(', ', $bad));
    }
    $inv = $browsers['warehouse']->get('/inventory')['body'];
    $check('warehouse sees stock counts but no peso valuation', str_contains($inv, 'Units in stock') && !str_contains($inv, 'Stock value') && !str_contains($inv, 'Avg cost'));
    $check('owner sees the inventory valuation', str_contains($browsers['owner']->get('/inventory')['body'], 'Stock value at cost'));
    if ($productId > 0) {
        $check('warehouse sees no margin on a product', !str_contains($browsers['warehouse']->get('/products/' . $productId)['body'], 'Margin'));
        $check('owner sees the margin section', str_contains($browsers['owner']->get('/products/' . $productId)['body'], 'Average cost'));
    }
    $page = $browsers['finance']->get('/products');
    $r = $browsers['finance']->post('/products', ['_token' => Browser::token($page), 'name' => 'Should not exist']);
    $check('finance cannot register a product (403)', $r['status'] === 403, (string) $r['status']);
    $page = $browsers['warehouse']->get('/inventory');
    $r = $browsers['warehouse']->post('/inventory/adjust', ['_token' => Browser::token($page), 'product_id' => (string) $productId, 'type' => 'adjustment_in', 'qty' => '5', 'reason' => 'x']);
    $check('warehouse cannot adjust stock (403)', $r['status'] === 403, (string) $r['status']);
    $page = $browsers['warehouse']->get('/products/create');
    $r = $browsers['warehouse']->post('/products', ['_token' => Browser::token($page), 'name' => '', 'reorder_level' => '5', 'status' => 'draft']);
    $back = $followRedirect($browsers['warehouse'], $r)['body'];
    $check('invalid product form comes back to the form with the error shown', $r['status'] === 302 && str_contains($location($r), '/products/create') && str_contains($back, 'is-invalid'), $location($r));
    $page = $browsers['owner']->get('/inventory/adjust');
    $r = $browsers['owner']->post('/inventory/adjust', ['_token' => Browser::token($page), 'product_id' => (string) $productId, 'type' => 'adjustment_out', 'qty' => '999999', 'reason' => 'QA: more than in stock']);
    $back = $followRedirect($browsers['owner'], $r)['body'];
    $check('removing more than in stock is refused with a message', str_contains($back, 'app-toast-danger') && str_contains($back, 'in stock; cannot remove 999999'), $location($r));
    $check('...and no movement was written', (int) $db->fetchValue("SELECT COUNT(*) FROM inventory_movements WHERE reason = 'QA: more than in stock'") === 0);
    $xss = $browsers['owner']->get('/products?q=' . rawurlencode('<script>alert(1)</script>'))['body'];
    $check('search text is escaped on the page', !str_contains($xss, '<script>alert(1)</script>'));

    // ---------------------------------------------------------------
    echo "\nStock-in pages by role (Phase 7)\n";
    $poId = (int) ($db->fetchValue('SELECT MIN(id) FROM purchases') ?? 0);
    $poPages = ['/purchases', '/purchases/create'];
    if ($poId > 0) {
        $poPages[] = '/purchases/' . $poId;
    }
    $poExpect = ['warehouse' => [], 'finance' => ['/purchases/create' => 403], 'owner' => []];
    foreach ($browsers as $role => $b) {
        $bad = [];
        foreach ($poPages as $p) {
            $want = $poExpect[$role][$p] ?? 200;
            $r = $b->get($p);
            if ($r['status'] !== $want) {
                $bad[] = "{$p}={$r['status']}";
            }
        }
        $check("{$role}: stock-in pages give the expected 200 or 403", $bad === [], implode(', ', $bad));
    }
    if ($poId > 0) {
        $whPo = $browsers['warehouse']->get('/purchases/' . $poId)['body'];
        $check('warehouse sees the purchase but no payments or balance', str_contains($whPo, 'Stock-in record') && !str_contains($whPo, 'Payments to supplier') && !str_contains($whPo, 'Balance'));
        $finPo = $browsers['finance']->get('/purchases/' . $poId)['body'];
        $check('finance sees payments, but no reverse button', str_contains($finPo, 'Payments to supplier') && !str_contains($finPo, 'Reverse this purchase'));
        $page = $browsers['finance']->get('/purchases/' . $poId);
        $r = $browsers['finance']->post('/purchases/' . $poId . '/reverse', ['_token' => Browser::token($page), 'reversal_reason' => 'QA should be refused']);
        $check('finance cannot reverse a purchase (403)', $r['status'] === 403, (string) $r['status']);
        $page = $browsers['warehouse']->get('/purchases/' . $poId);
        $r = $browsers['warehouse']->post('/purchases/' . $poId . '/payments', ['_token' => Browser::token($page), 'amount' => '1', 'financial_account_id' => '1', 'payment_method' => 'cash', 'payment_date' => date('Y-m-d')]);
        $check('warehouse cannot record supplier payments (403)', $r['status'] === 403, (string) $r['status']);
    }
    $page = $browsers['finance']->get('/purchases');
    $r = $browsers['finance']->post('/purchases', ['_token' => Browser::token($page)]);
    $check('finance cannot record stock-in (403)', $r['status'] === 403, (string) $r['status']);
    $page = $browsers['warehouse']->get('/purchases/create');
    $before = (int) $db->fetchValue('SELECT COUNT(*) FROM purchases');
    $r = $browsers['warehouse']->post('/purchases', ['_token' => Browser::token($page), 'idempotency_key' => bin2hex(random_bytes(32)), 'purchase_date' => date('Y-m-d'), 'items' => []]);
    $back = $followRedirect($browsers['warehouse'], $r)['body'];
    $check('empty stock-in comes back to the form with errors and saves nothing',
        str_contains($location($r), '/purchases/create') && str_contains($back, 'Add at least one product') && (int) $db->fetchValue('SELECT COUNT(*) FROM purchases') === $before, $location($r));

    // ---------------------------------------------------------------
    echo "\nPoint of sale by role (Phase 8)\n";
    $soId = (int) ($db->fetchValue('SELECT MIN(id) FROM sales_orders') ?? 0);
    $soPages = ['/pos', '/sales'];
    if ($soId > 0) {
        array_push($soPages, '/sales/' . $soId, '/sales/' . $soId . '/receipt');
    }
    foreach ($browsers as $role => $b) {
        $bad = [];
        foreach ($soPages as $p) {
            $want = $role === 'warehouse' ? 403 : 200;
            $r = $b->get($p);
            if ($r['status'] !== $want) {
                $bad[] = "{$p}={$r['status']}";
            }
        }
        $check("{$role}: sales pages give " . ($role === 'warehouse' ? '403 (no sales access)' : '200'), $bad === [], implode(', ', $bad));
    }
    $page = $browsers['finance']->get('/pos');
    $check('POS page carries the product catalogue as JSON, not inline script', str_contains($page['body'], 'type="application/json" id="pos-data"') && str_contains($page['body'], 'js/pos.js'));
    $before = (int) $db->fetchValue('SELECT COUNT(*) FROM sales_orders');
    $r = $browsers['finance']->post('/pos/checkout', ['_token' => Browser::token($page), 'idempotency_key' => bin2hex(random_bytes(32)), 'customer_type' => 'walk_in', 'items' => []]);
    $back = $followRedirect($browsers['finance'], $r)['body'];
    $check('empty cart comes back to the POS with the reason, nothing saved',
        str_contains($location($r), '/pos') && str_contains($back, 'cart is empty') && (int) $db->fetchValue('SELECT COUNT(*) FROM sales_orders') === $before, $location($r));
    $page = $browsers['warehouse']->get('/inventory');
    $r = $browsers['warehouse']->post('/pos/checkout', ['_token' => Browser::token($page)]);
    $check('warehouse cannot check out (403)', $r['status'] === 403, (string) $r['status']);
    if ($soId > 0) {
        $finSale = $browsers['finance']->get('/sales/' . $soId)['body'];
        $check('finance sees cost and profit, but no void form', str_contains($finSale, 'Gross profit') && !str_contains($finSale, 'Void this sale'));
        $check('owner sees the void form', str_contains($browsers['owner']->get('/sales/' . $soId)['body'], 'Void this sale'));
        $page = $browsers['finance']->get('/sales/' . $soId);
        $r = $browsers['finance']->post('/sales/' . $soId . '/void', ['_token' => Browser::token($page), 'void_reason' => 'QA should be refused']);
        $check('finance cannot void a sale (403)', $r['status'] === 403, (string) $r['status']);
        $rc = $browsers['finance']->get('/sales/' . $soId . '/receipt')['body'];
        $check('receipt is a standalone page with its own CSS and no inline script', str_contains($rc, 'css/receipt.css') && str_contains($rc, 'ACKNOWLEDGEMENT RECEIPT') && !preg_match('#<script>(?!</script>)#', $rc));
    }

    // ---------------------------------------------------------------
    echo "\nDistributors and profit by role (Phase 9)\n";
    $dId = (int) ($db->fetchValue('SELECT MIN(id) FROM distributors') ?? 0);
    $dPages = ['/distributors' => [403, 200, 200], '/distributors/create' => [403, 403, 200]];
    if ($dId > 0) {
        $dPages['/distributors/' . $dId] = [403, 200, 200];
        $dPages['/distributors/' . $dId . '/edit'] = [403, 403, 200];
        $dPages['/distributors/' . $dId . '?print=1'] = [403, 200, 200];
    }
    foreach (['warehouse' => 0, 'finance' => 1, 'owner' => 2] as $role => $col) {
        $bad = [];
        foreach ($dPages as $p => $want) {
            $r = $browsers[$role]->get($p);
            if ($r['status'] !== $want[$col]) {
                $bad[] = "{$p}={$r['status']}";
            }
        }
        $check("{$role}: distributor pages give the expected status", $bad === [], implode(', ', $bad));
    }
    $finList = $browsers['finance']->get('/distributors')['body'];
    $check('finance sees profit and margin, read-only (no register button)', str_contains($finList, 'Gross profit') && str_contains($finList, 'Margin') && !str_contains($finList, 'Register distributor'));
    if ($dId > 0) {
        $finD = $browsers['finance']->get('/distributors/' . $dId)['body'];
        $check('finance distributor page: profit by product, history, no edit or deactivate', str_contains($finD, 'Profit by product') && str_contains($finD, 'Transaction history')
            && !str_contains($finD, 'distributors/' . $dId . '/edit') && !str_contains($finD, '>Deactivate<'));
        $page = $browsers['finance']->get('/distributors/' . $dId);
        $r = $browsers['finance']->post('/distributors/' . $dId, ['_token' => Browser::token($page), '_method' => 'PUT', 'name' => 'Hacked', 'distributor_type' => 'distributor']);
        $check('finance cannot edit a distributor (403)', $r['status'] === 403, (string) $r['status']);
        $r = $browsers['finance']->post('/distributors/' . $dId . '/status', ['_token' => Browser::token($page), 'status' => 'inactive']);
        $check('finance cannot deactivate a distributor (403)', $r['status'] === 403, (string) $r['status']);
        $page = $browsers['warehouse']->get('/inventory');
        $r = $browsers['warehouse']->post('/distributors/' . $dId . '/payments', ['_token' => Browser::token($page), 'amount' => '1', 'payment_method' => 'cash', 'financial_account_id' => '1']);
        $check('warehouse cannot record distributor payments (403)', $r['status'] === 403, (string) $r['status']);
    }
    $whDash = $browsers['warehouse']->get('/')['body'];
    $check('warehouse dashboard shows no distributor or profit figures', !str_contains($whDash, 'Distributor balances') && !str_contains($whDash, 'Gross profit') && !str_contains($whDash, 'profit'));
    $page = $browsers['finance']->get('/distributors');
    $r = $browsers['finance']->post('/distributors', ['_token' => Browser::token($page), 'name' => 'QA should be refused', 'distributor_type' => 'distributor']);
    $check('finance cannot register a distributor (403)', $r['status'] === 403, (string) $r['status']);

    // ---------------------------------------------------------------
    echo "\nFunds and expenses by role (Phase 10)\n";
    $expId = (int) ($db->fetchValue('SELECT MIN(id) FROM expenses') ?? 0);
    $acctId = (int) ($db->fetchValue('SELECT MIN(id) FROM financial_accounts') ?? 0);
    $fPages = ['/funds', '/funds/transactions', '/funds/accounts', '/funds/supplier-deposits', '/funds/entry', '/funds/transfer',
        '/expenses', '/expenses/create', '/expenses/summary', '/expenses/categories'];
    if ($expId > 0) {
        $fPages[] = '/expenses/' . $expId;
    }
    if ($acctId > 0) {
        $fPages[] = '/funds/transactions?account=' . $acctId;
        $fPages[] = '/funds/accounts/' . $acctId . '/edit';
    }
    foreach ($browsers as $role => $b) {
        $bad = [];
        foreach ($fPages as $p) {
            $want = $role === 'warehouse' ? 403 : 200;
            $r = $b->get($p);
            if ($r['status'] !== $want) {
                $bad[] = "{$p}={$r['status']}";
            }
        }
        $check("{$role}: finance pages give " . ($role === 'warehouse' ? '403 (no financial information)' : '200'), $bad === [], implode(', ', $bad));
    }
    $page = $browsers['warehouse']->get('/inventory');
    foreach (['/expenses' => ['amount' => '1'], '/funds/entry' => ['kind' => 'capital', 'amount' => '1'], '/funds/transfer' => ['amount' => '1'], '/funds/accounts' => ['name' => 'QA', 'account_type' => 'cash']] as $url => $fields) {
        $r = $browsers['warehouse']->post($url, ['_token' => Browser::token($page)] + $fields);
        $check("warehouse cannot POST {$url} (403)", $r['status'] === 403, (string) $r['status']);
    }
    $before = (int) $db->fetchValue('SELECT COUNT(*) FROM expenses');
    $page = $browsers['finance']->get('/expenses/create');
    $evil = tempnam(sys_get_temp_dir(), 'qa');
    file_put_contents($evil, '<?php echo "pwned"; ?>');
    $r = $browsers['finance']->postFiles('/expenses', ['_token' => Browser::token($page), 'expense_category_id' => '', 'description' => '', 'amount' => ''], ['attachment' => [$evil, 'receipt.php.jpg', 'image/jpeg']]);
    @unlink($evil);
    $back = $followRedirect($browsers['finance'], $r)['body'];
    $check('expense with a disguised PHP file is refused and nothing is saved',
        str_contains($back, 'not allowed') && (int) $db->fetchValue('SELECT COUNT(*) FROM expenses') === $before, $location($r));
    $before = (int) $db->fetchValue('SELECT COUNT(*) FROM funds_transactions');
    $page = $browsers['finance']->get('/funds/entry');
    $r = $browsers['finance']->post('/funds/entry', ['_token' => Browser::token($page), 'kind' => 'capital', 'financial_account_id' => (string) $acctId, 'amount' => '-50', 'txn_date' => '2099-01-01', 'description' => 'QA']);
    $back = $followRedirect($browsers['finance'], $r)['body'];
    $check('negative amount and future date refused, nothing written', str_contains($back, 'greater than zero') && str_contains($back, 'future')
        && (int) $db->fetchValue('SELECT COUNT(*) FROM funds_transactions') === $before);
    $whDash = $browsers['warehouse']->get('/')['body'];
    $check('warehouse dashboard and menu show no funds or expenses', !str_contains($whDash, '/funds') && !str_contains($whDash, '/expenses') && !str_contains($whDash, 'Available funds'));
    if ($expId > 0) {
        $check('warehouse cannot download expense documents (403)', $browsers['warehouse']->get('/expenses/' . $expId . '/document')['status'] === 403);
    }
    $r = $anon->request('GET', preg_replace('#/public$#', '', $base) . '/storage/private_uploads/');
    $check('uploaded documents are not reachable by URL', in_array($r['status'], [403, 404], true), (string) $r['status']);

    // ---------------------------------------------------------------
    echo "\nReports and audit trail by role (Phase 11)\n";
    $slugs = array_keys(\App\Services\ReportService::REPORTS);
    foreach ($browsers as $role => $b) {
        $bad = [];
        foreach (array_merge(['/reports', '/audit'], array_map(static fn ($s) => '/reports/' . $s, $slugs)) as $p) {
            $want = $role === 'warehouse' ? 403 : 200;
            $r = $b->get($p);
            if ($r['status'] !== $want) {
                $bad[] = "{$p}={$r['status']}";
            }
        }
        $check("{$role}: every report and the audit trail give " . ($role === 'warehouse' ? '403' : '200'), $bad === [], implode(', ', $bad));
    }
    $check('unknown report gives 404', $browsers['owner']->get('/reports/no-such-report')['status'] === 404);
    $check('finance may view but not export (403)', $browsers['finance']->get('/reports/sales-daily/export?format=csv')['status'] === 403
        && $browsers['finance']->get('/audit/export?format=csv')['status'] === 403);
    $check('finance sees no export buttons', !str_contains($browsers['finance']->get('/reports/sales-daily')['body'], 'Export CSV'));
    $csv = $browsers['owner']->get('/reports/sales-monthly/export?format=csv&from=2026-01-01&to=2026-11-30');
    $check('owner exports CSV: attachment, UTF-8 BOM, header row', $csv['status'] === 200 && str_starts_with($csv['headers']['content-type'][0] ?? '', 'text/csv')
        && str_contains($csv['headers']['content-disposition'][0] ?? '', 'attachment') && str_starts_with($csv['body'], "\xEF\xBB\xBF") && str_contains($csv['body'], 'Net sales'));
    $xl = $browsers['owner']->get('/reports/sales-monthly/export?format=xlsx');
    if (\App\Support\ReportExporter::xlsxAvailable()) {
        $check('owner exports Excel (.xlsx is a zip: starts with PK)', $xl['status'] === 200 && str_starts_with($xl['body'], 'PK'));
    } else {
        $check('Excel without PhpSpreadsheet: back to the report with an explanation', $xl['status'] === 302 && str_contains($followRedirect($browsers['owner'], $xl)['body'], 'composer install'));
    }
    $check('each export is itself audited', (int) $db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'report.exported' AND user_id = ? AND created_at >= NOW() - INTERVAL 5 MINUTE", [$qaOwnId]) >= 1);
    $audit = $browsers['finance']->get('/audit?action=auth.login_failed')['body'];
    $check('failed sign-ins appear in the audit trail', str_contains($audit, 'auth.login_failed'));
    $page = $browsers['owner']->get('/audit');
    foreach (['POST', 'PUT', 'DELETE'] as $verb) {
        $r = $browsers['owner']->request('POST', $base . '/audit/1', ['_token' => Browser::token($page), '_method' => $verb]);
        $check("audit entries cannot be changed through the web ({$verb} → 405)", $r['status'] === 405, (string) $r['status']);
    }
    $xss = $browsers['finance']->get('/audit?q=' . rawurlencode('<script>alert(1)</script>'))['body'];
    $check('audit search text is escaped', !str_contains($xss, '<script>alert(1)</script>'));

    // ---------------------------------------------------------------
    echo "\nUser management and system settings (Phase 12)\n";
    $qaAdm = 'qa_adm_' . $suffix;
    $qaAdmId = $makeRoleUser('admin', $qaAdm);
    $adminB = new Browser($base);
    $adminB->login($qaAdm, $password, '/', 'admin');
    $browsers['admin'] = $adminB;
    $adminPages = ['/users', '/users/permissions', '/settings', '/users/' . $qaWhId];
    foreach ($browsers as $role => $b) {
        $want = in_array($role, ['owner', 'admin'], true) ? 200 : 403;
        $bad = [];
        foreach ($adminPages as $p) {
            if (($st = $b->get($p)['status']) !== $want) {
                $bad[] = "{$p}={$st}";
            }
        }
        $check("{$role}: users, permissions and settings give {$want}", $bad === [], implode(', ', $bad));
    }
    $own = $browsers['owner'];
    $check('owner: add/edit user pages give 403', $own->get('/users/create')['status'] === 403 && $own->get('/users/' . $qaWhId . '/edit')['status'] === 403);
    $check('owner sees no change buttons', !str_contains($own->get('/users/' . $qaWhId)['body'], 'Reset password now')
        && !str_contains($own->get('/settings')['body'], 'Save security') && !str_contains($own->get('/users/permissions')['body'], 'Save Finance'));
    $tok = Browser::token($own->get('/users'));
    $hashBefore = $db->fetchValue('SELECT password_hash FROM users WHERE id = ?', [$qaWhId]);
    $ownerPosts = [
        ['/users/' . $qaWhId . '/status', ['status' => 'inactive']],
        ['/users/' . $qaWhId . '/reset-password', []],
        ['/users/' . $qaWhId . '/reset-link', []],
        ['/users', ['username' => 'qa_bad_' . $suffix, 'full_name' => 'Nope', 'email' => 'nope_' . $suffix . '@qa.invalid', 'role' => 'admin']],
        ['/settings/security', ['_method' => 'PUT', 'security__password_min_length' => '12']],
        ['/users/permissions/finance', ['_method' => 'PUT', 'permissions' => ['reports.export']]],
        ['/users/permissions/restore', []],
    ];
    $bad = [];
    foreach ($ownerPosts as [$p, $fields]) {
        if (($st = $own->post($p, ['_token' => $tok] + $fields)['status']) !== 403) {
            $bad[] = "{$p}={$st}";
        }
    }
    $check('owner: every change is refused (403 ×7)', $bad === [], implode(', ', $bad));
    $check('… and nothing changed', $db->fetchValue('SELECT password_hash FROM users WHERE id = ?', [$qaWhId]) === $hashBefore
        && (int) $db->fetchValue('SELECT is_active FROM users WHERE id = ?', [$qaWhId]) === 1
        && (int) $db->fetchValue('SELECT COUNT(*) FROM users WHERE username = ?', ['qa_bad_' . $suffix]) === 0);

    // Admin: create a user, see the one-time password once, sign in with it.
    $form = $adminB->get('/users/create');
    $newUser = 'qa_new_' . $suffix;
    $r = $adminB->post('/users', ['_token' => Browser::token($form), 'username' => $newUser, 'full_name' => 'QA <b>New</b>', 'email' => $newUser . '@qa.invalid', 'role' => 'warehouse']);
    preg_match('/id="one-time-secret"[^>]*value="([^"]+)"/', $r['body'], $m);
    $temp = html_entity_decode($m[1] ?? '', ENT_QUOTES);
    $newId = (int) $db->fetchValue('SELECT id FROM users WHERE username = ?', [$newUser]);
    $check('admin adds a user: one-time password shown, page not cached', $r['status'] === 200 && strlen($temp) === 16
        && str_contains($r['headers']['cache-control'][0] ?? '', 'no-store'));
    $check('user name is escaped on the page', !str_contains($r['body'], '<b>New</b>') && str_contains($r['body'], '&lt;b&gt;New'));
    $nb = new Browser($base);
    $lr = $nb->login($newUser, $temp);
    $check('the new user signs in and must choose a password first', str_contains($location($lr) ?: '', '/account/password') || str_contains($followRedirect($nb, $lr)['body'], 'new password'));
    $show = $adminB->get('/users/' . $newId);
    $r = $adminB->post('/users/' . $newId . '/reset-password', ['_token' => Browser::token($show)]);
    preg_match('/id="one-time-secret"[^>]*value="([^"]+)"/', $r['body'], $m);
    $check('admin resets the password: new one-time password, old one stops working, user signed out',
        isset($m[1]) && $m[1] !== $temp && $redirectsToLogin($nb->get('/')) && $redirectsToLogin((new Browser($base))->login($newUser, $temp)));
    $r = $adminB->post('/users/' . $newId . '/reset-link', ['_token' => Browser::token($show)]);
    $check('admin creates a reset link (shown once, not cached)', (bool) preg_match('#/reset-password/[0-9a-f]{64}#', $r['body']) && str_contains($r['headers']['cache-control'][0] ?? '', 'no-store'));
    $r = $adminB->post('/users/' . $qaAdmId . '/status', ['_token' => Browser::token($show), 'status' => 'inactive']);
    $check('admin cannot deactivate their own account', (int) $db->fetchValue('SELECT is_active FROM users WHERE id = ?', [$qaAdmId]) === 1
        && str_contains($followRedirect($adminB, $r)['body'], 'cannot deactivate your own'));
    $r = $adminB->post('/users/' . $newId . '/status', ['_token' => Browser::token($show), 'status' => 'inactive']);
    $check('admin deactivates a user', (int) $db->fetchValue('SELECT is_active FROM users WHERE id = ?', [$newId]) === 0);

    // Guardrails over HTTP.
    $perm = $adminB->get('/users/permissions');
    $r = $adminB->post('/users/permissions/warehouse', ['_token' => Browser::token($perm), '_method' => 'PUT',
        'permissions' => ['inventory.view', 'items.view', 'items.manage', 'purchases.view', 'purchases.manage', 'import.run', 'finance.view']]);
    $whFinance = (int) $db->fetchValue("SELECT COUNT(*) FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id WHERE r.code = 'warehouse' AND p.code = 'finance.view'");
    $check('admin cannot give Warehouse a financial permission', $whFinance === 0 && str_contains($followRedirect($adminB, $r)['body'], 'must not see financial information'));
    $r = $adminB->post('/users/permissions/admin', ['_token' => Browser::token($perm), '_method' => 'PUT', 'permissions' => []]);
    $check('the Admin role cannot be stripped', (int) $db->fetchValue("SELECT COUNT(*) FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE r.code = 'admin'")
        === (int) $db->fetchValue('SELECT COUNT(*) FROM permissions'));
    $set = $adminB->get('/settings');
    $minBefore = $db->fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'security.password_min_length'");
    $r = $adminB->post('/settings/security', ['_token' => Browser::token($set), '_method' => 'PUT', 'security__password_min_length' => '4',
        'security__login_max_attempts' => '5', 'security__lockout_minutes' => '15', 'security__ip_max_failures' => '1000', 'security__session_idle_minutes' => '30',
        'security__reset_link_minutes' => '30', 'security__admin_reset_link_hours' => '24']);
    $check('settings: a too-short password minimum is refused and nothing saved', $db->fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'security.password_min_length'") === $minBefore
        && str_contains($followRedirect($adminB, $r)['body'], 'from 8 to 64'));
    $secrets = array_filter([(string) env('DB_PASSWORD'), (string) env('APP_KEY')], static fn ($v) => strlen($v) >= 6);
    $leak = false;
    foreach ($secrets as $sec) {
        $leak = $leak || str_contains($set['body'], $sec);
    }
    $check('settings page never shows database passwords or keys', !$leak && !str_contains($set['body'], 'DB_PASSWORD'));

    // ---------------------------------------------------------------
    echo "\nExcel import (Phase 13)\n";
    $wb = dirname(__DIR__) . '/fixtures/NATURGANIC_CORPO_SALESofficial_5.xlsx';
    $check('finance: import pages give 403 (no import.run)', $browsers['finance']->get('/imports')['status'] === 403 && $browsers['finance']->get('/imports/template/products.csv')['status'] === 403);
    $wh = $browsers['warehouse'];
    $page = $wh->get('/imports');
    $check('warehouse sees only products and suppliers imports', $page['status'] === 200 && str_contains($page['body'], 'type=suppliers') && !str_contains($page['body'], 'type=opening_stock')
        && !str_contains($page['body'], 'type=expenses') && !str_contains($page['body'], 'type=distributors'));
    $t = $wh->get('/imports/template/products.xlsx');
    $check('warehouse downloads the products template (xlsx attachment)', $t['status'] === 200 && str_starts_with($t['body'], 'PK') && str_contains($t['headers']['content-disposition'][0] ?? '', 'attachment'));
    $check('warehouse: expenses and opening-stock templates give 403', $wh->get('/imports/template/expenses.csv')['status'] === 403 && $wh->get('/imports/template/opening_stock.csv')['status'] === 403);
    $form = $wh->get('/imports/new');
    $r = $wh->postFiles('/imports', ['_token' => Browser::token($form), 'type' => 'opening_stock'], ['file' => [$wb, 'stock.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']]);
    $check('warehouse cannot upload an opening-stock import', $r['status'] === 302 && str_contains($followRedirect($wh, $r)['body'], 'not allowed to run this kind of import'));
    $evil = tempnam(sys_get_temp_dir(), 'ev');
    file_put_contents($evil, "<?php echo 'pwned'; ?>\nName\n");
    $r = $wh->postFiles('/imports', ['_token' => Browser::token($form), 'type' => 'products'], ['file' => [$evil, 'list.php.csv', 'text/csv']]);
    @unlink($evil);
    $check('a .php.csv upload is refused', str_contains($followRedirect($wh, $r)['body'], 'not allowed'));
    $batchesBefore = (int) $db->fetchValue('SELECT COUNT(*) FROM import_batches');
    $ownB = $browsers['owner'];
    $form = $ownB->get('/imports/new');
    $r = $ownB->postFiles('/imports', ['_token' => Browser::token($form), 'type' => 'products'], ['file' => [$wb, 'NATURGANIC_CORPO_SALESofficial_5.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']]);
    $impId = (int) $db->fetchValue('SELECT MAX(id) FROM import_batches');
    $map = $followRedirect($ownB, $r);
    $check('owner uploads the business workbook: the product sheet and columns are found', (int) $db->fetchValue('SELECT COUNT(*) FROM import_batches') === $batchesBefore + 1
        && str_contains($map['body'], 'REGISTER THE ITEM') && str_contains($map['body'], 'B — Name'));
    $stored = (string) $db->fetchValue('SELECT stored_path FROM import_batches WHERE id = ?', [$impId]);
    $check('the uploaded file is not reachable by URL', $anon->get('/../storage/private_uploads/' . $stored)['status'] >= 400 && $ownB->get('/storage/private_uploads/' . $stored)['status'] >= 400);
    preg_match_all('/<select[^>]*name="map\[(\w+)\]"[^>]*>.*?<\/select>/s', $map['body'], $sel, PREG_SET_ORDER);
    $fields = ['_token' => Browser::token($map), 'sheet' => 'REGISTER THE ITEM', 'header_row' => '8', 'duplicates' => 'skip'];
    foreach ($sel as $sm) {
        preg_match('/<option value="(\d*)" selected/', $sm[0], $o);
        $fields['map[' . $sm[1] . ']'] = $o[1] ?? '';
    }
    $r = $ownB->post('/imports/' . $impId . '/map', $fields);
    $pv = $followRedirect($ownB, $r);
    $check('preview: all 13 workbook products are recognised as already registered', str_contains($pv['body'], 'WAKOUCHA BLACK TEA') && (int) substr_count($pv['body'], 'Duplicate, skip') === 13);
    $check('warehouse cannot open an import it may not run (403)', $makeRoleUser !== null && (function () use ($db, $impId, $wh, $qaOwnId): bool {
        $db->execute("UPDATE import_batches SET entity = 'opening_stock' WHERE id = ?", [$impId]);
        $st = $wh->get('/imports/' . $impId . '/preview')['status'];
        $db->execute("UPDATE import_batches SET entity = 'products' WHERE id = ?", [$impId]);
        return $st === 403;
    })());
    $r = $ownB->post('/imports/' . $impId . '/confirm', ['_token' => Browser::token($pv)]);
    $check('confirm without ticking the box is refused', (string) $db->fetchValue('SELECT status FROM import_batches WHERE id = ?', [$impId]) === 'previewed');
    $r = $ownB->post('/imports/' . $impId . '/cancel', ['_token' => Browser::token($pv)]);
    $check('owner cancels: nothing imported, kept in history', (string) $db->fetchValue('SELECT status FROM import_batches WHERE id = ?', [$impId]) === 'cancelled'
        && str_contains($followRedirect($ownB, $r)['body'], 'Cancelled'));
    @unlink(storage_path('private_uploads/' . $stored));

    // ---------------------------------------------------------------
    echo "\nPhase 14 audit fixes\n";
    $h = (new Browser($base))->get('/health');
    $check('anonymous /health shows only ok/fail (no versions, names or record numbers)', str_starts_with($h['headers']['content-type'][0] ?? '', 'application/json')
        && !str_contains($h['body'], 'checks') && !str_contains($h['body'], 'PHP'));
    $check('the Owner sees the full system check', str_contains($browsers['owner']->get('/health')['body'], 'Data consistency'));
    $check('Warehouse and Finance see only ok/fail', !str_contains($browsers['warehouse']->get('/health')['body'], 'Data consistency')
        && !str_contains($browsers['finance']->get('/health')['body'], 'Data consistency'));
    $supWithProduct = (int) ($db->fetchValue('SELECT supplier_id FROM products WHERE supplier_id IS NOT NULL LIMIT 1') ?? 0);
    if ($supWithProduct > 0) {
        $check('a supplier page with products opens (was HTTP 500)', $browsers['warehouse']->get('/suppliers/' . $supWithProduct)['status'] === 200);
    }

    // ---------------------------------------------------------------
    echo "\nInjection sweep over every page (Phase 14)\n";
    $payloads = ["' OR '1'='1", '1; DROP TABLE users; --', '"><img src=x onerror=alert(1)>', "1' UNION SELECT password_hash FROM users -- ", '../../.env', '%00', str_repeat('9', 40)];
    $params = ['q', 'from', 'to', 'status', 'page', 'type', 'category', 'product', 'supplier', 'distributor', 'account', 'user', 'cashier', 'action',
        'entity', 'entity_id', 'result', 'role', 'method', 'customer', 'group', 'show', 'sheet', 'header_row', 'format', 'next'];
    $getPages = [];
    foreach (App::router()->routes() as $route) {
        if (in_array('GET', $route->methods(), true) && !str_contains($route->path(), '{') && !in_array($route->getName(), ['logout', 'health'], true)) {
            $getPages[] = $route->path();
        }
    }
    $broken = [];
    $reflected = [];
    foreach ($getPages as $pagePath) {
        foreach ($payloads as $pl) {
            $r = $browsers['owner']->get($pagePath . '?' . http_build_query(array_fill_keys($params, $pl)));
            if ($r['status'] >= 500 || preg_match('/SQLSTATE|PDOException|syntax error|Stack trace/i', $r['body'])) {
                $broken[] = "{$pagePath} ({$r['status']})";
            }
            if (str_starts_with($r['headers']['content-type'][0] ?? '', 'text/html') && str_contains($r['body'], '<img src=x onerror=alert(1)>')) {
                $reflected[] = $pagePath;
            }
        }
    }
    $check(count($getPages) . ' pages × ' . count($payloads) . ' hostile values in ' . count($params) . ' parameters: no server error, no SQL error', $broken === [], implode(', ', array_unique($broken)));
    $check('… and no hostile value is reflected unescaped (XSS)', $reflected === [], implode(', ', array_unique($reflected)));
    $check('… and the users table is still there', (int) $db->fetchValue('SELECT COUNT(*) FROM users') > 0);

    // ---------------------------------------------------------------
    echo "\nSeparate Owner and Admin sign-in pages\n";
    if (!isset($qaAdm)) {
        $qaAdm = 'qa_adm_' . $suffix;
        $qaAdmId = $makeRoleUser('admin', $qaAdm);
    }
    $portalCases = [
        // [username, page, may sign in?]
        [$qaOwn, 'owner', true], [$qaOwn, 'admin', false], [$qaOwn, 'staff', false],
        [$qaAdm, 'admin', true], [$qaAdm, 'owner', false], [$qaAdm, 'staff', false],
        [$qaWh, 'staff', true], [$qaWh, 'owner', false], [$qaWh, 'admin', false],
    ];
    foreach ($portalCases as [$u, $portal, $ok]) {
        $pb = new Browser($base);
        $r = $pb->login($u, $password, '/', $portal);
        $signedIn = $r['status'] === 302 && !preg_match('#/(login|ownerlogin|adminlogin)(\?|$)#', $location($r));
        $check("{$u} at the {$portal} page: " . ($ok ? 'signed in' : 'refused'), $signedIn === $ok, $location($r));
    }
    $ob = new Browser($base);
    $ob->login($qaOwn, $password, '/', 'owner');
    $ab = new Browser($base);
    $ab->login($qaAdm, $password, '/', 'admin');
    $check('Owner opens /owner (200)', $ob->get('/owner')['status'] === 200);
    $check('Owner typing /admin gets 403', $ob->get('/admin')['status'] === 403);
    $check('Admin opens /admin (200)', $ab->get('/admin')['status'] === 200);
    $check('Admin typing /owner gets 403', $ab->get('/owner')['status'] === 403);
    $check('signed out, /owner goes to the Owner sign-in page', str_contains($location($anon->get('/owner')), '/ownerlogin'));
    $check('signed out, /admin goes to the Admin sign-in page', str_contains($location($anon->get('/admin')), '/adminlogin'));

    // ---------------------------------------------------------------
    echo "\nFiles that must never be served\n";
    $root = preg_replace('#/public$#', '', $base);
    foreach (['/.env', '/config/database.php', '/storage/logs/', '/app/Core/Database.php', '/database/schema.sql'] as $p) {
        $r = $anon->request('GET', $root . $p);
        $check("{$p} is not served", in_array($r['status'], [302, 403, 404], true) && !str_contains($r['body'], 'DB_PASSWORD') && !str_contains($r['body'], 'CREATE TABLE'), (string) $r['status']);
    }
} finally {
    $db->execute("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'security.ip_max_failures'", [$ipSetting ?? '20']);
    foreach ([$qaUserId, $qaLockId, $qaWhId ?? 0, $qaOwnId ?? 0, $newId ?? 0, $qaAdmId ?? 0] as $id) {
        try {
            (new AccountService($db))->deactivate($id);
        } catch (Throwable) {
        }
    }
}

echo "\n{$passed} passed, {$failed} failed\n";
echo "QA accounts {$qaUser}, {$qaLock}, {$qaWh} and {$qaOwn} were deactivated (users are never deleted).\n";
exit($failed === 0 ? 0 : 1);
