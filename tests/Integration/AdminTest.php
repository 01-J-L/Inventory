<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\View;
use App\Exceptions\ValidationException;
use App\Services\AccountService;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\PasswordResetService;
use App\Services\PermissionAdminService;
use App\Services\PermissionService;
use App\Services\SettingsService;
use App\Support\SettingsCatalog;
use DomainException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 12 completion test: user management, permissions and system
 * settings, including the last-Admin rule and the read-only Owner.
 */
final class AdminTest extends TestCase
{
    private Database $db;
    private AccountService $accounts;
    private int $admin;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        PermissionService::clearCache();
        AuditService::useDatabase($this->db);
        Auth::useService(new AuthService($this->db));
        $_SESSION = [];
        $this->accounts = new AccountService($this->db);
        $this->admin = $this->user('adm_one', 'admin');
        // Admins left behind by tests/concurrency/admin_race.php: this test assumes adm_one is the only one.
        $this->db->execute(
            "UPDATE users SET is_active = 0, deactivated_at = UTC_TIMESTAMP()
              WHERE is_active = 1 AND id <> ? AND role_id = (SELECT id FROM roles WHERE code = 'admin')",
            [$this->admin]
        );
    }

    public function tearDown(): void
    {
        Auth::useService(null);
        SettingsService::useDatabase(null);
        SettingsService::clearCache();
        PermissionService::useDatabase(null);
        PermissionService::clearCache();
        AuditService::useDatabase(null);
        $_SESSION = [];
        if ($this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    private function user(string $username, string $role, bool $active = true): int
    {
        return $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
            'username' => $username, 'email' => $username . '@example.test', 'full_name' => ucfirst($username) . ' Test',
            'password_hash' => password_hash('Halaman-2026-ok', PASSWORD_BCRYPT, ['cost' => 4]),
            'is_active' => $active ? 1 : 0,
            'deactivated_at' => $active ? null : gmdate('Y-m-d H:i:s'),
        ]);
    }

    private function auditCount(string $action, ?int $entityId = null): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM audit_logs WHERE action = ?' . ($entityId === null ? '' : ' AND entity_id = ?'),
            $entityId === null ? [$action] : [$action, $entityId]
        );
    }

    private function signIn(string $username, string $password = 'Halaman-2026-ok'): array
    {
        $_SESSION = [];
        $svc = Auth::service();
        $r = $svc->attempt($username, $password, '10.0.0.9');
        $this->assertSame(AuthService::OK, $r['status'], "sign-in as {$username}");
        $svc->login($r['user'], '10.0.0.9');
        Auth::forget();
        return $r['user'];
    }

    private function activeSessions(int $userId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM user_sessions WHERE user_id = ? AND revoked_at IS NULL', [$userId]);
    }

    // ---------------------------------------------------------------- accounts

    public function testCreateGivesAOneTimePasswordThatMustBeChanged(): void
    {
        $r = $this->accounts->create('new_cashier', 'finance', 'New Cashier', 'Cashier@Example.test', $this->admin);
        $u = $this->accounts->find($r['id']);
        $this->assertSame('finance', $u['role']);
        $this->assertSame('cashier@example.test', $u['email'], 'email stored in lower case');
        $this->assertSame(1, (int) $u['must_change_password']);
        $this->assertSame(16, strlen($r['password']));
        $this->assertFalse(str_contains((string) $this->db->fetchValue('SELECT password_hash FROM users WHERE id = ?', [$r['id']]), $r['password']), 'only a hash is stored');
        $attempt = (new AuthService($this->db))->attempt('new_cashier', $r['password'], '10.0.0.9');
        $this->assertSame(AuthService::OK, $attempt['status'], 'the one-time password signs in');
        $this->assertSame(1, $this->auditCount('user.created', $r['id']));
        $this->assertThrows(DomainException::class, fn () => $this->accounts->create('new_cashier', 'finance', 'X Y', 'other@example.test', $this->admin), 'username taken');
    }

    public function testEditChangesNameEmailAndRoleAndSignsOutOnRoleChange(): void
    {
        $id = $this->user('ed_user', 'warehouse');
        $this->signIn('ed_user');
        $this->assertSame(1, $this->activeSessions($id));

        $this->accounts->update($id, ['full_name' => 'Edna Reyes', 'email' => 'edna@example.test', 'role' => 'warehouse'], $this->admin);
        $this->assertSame(1, $this->activeSessions($id), 'name/email edit keeps the session');
        $log = $this->db->fetch("SELECT before_json, after_json FROM audit_logs WHERE action = 'user.updated' AND entity_id = ?", [$id]);
        $this->assertSame(['full_name' => 'Ed_user Test', 'email' => 'ed_user@example.test'], json_decode($log['before_json'], true));
        $this->assertSame(['full_name' => 'Edna Reyes', 'email' => 'edna@example.test'], json_decode($log['after_json'], true));

        $this->accounts->update($id, ['full_name' => 'Edna Reyes', 'email' => 'edna@example.test', 'role' => 'finance'], $this->admin);
        $this->assertSame('finance', $this->accounts->find($id)['role']);
        $this->assertSame(0, $this->activeSessions($id), 'role change ends every session');
        $this->assertSame(1, $this->auditCount('user.role_changed', $id));

        $other = $this->user('ed_other', 'finance');
        $e = $this->assertThrows(ValidationException::class, fn () => $this->accounts->update($other, ['full_name' => 'Other', 'email' => 'EDNA@example.test', 'role' => 'finance'], $this->admin));
        $this->assertTrue(isset($e->errors()['email']), 'duplicate email is a field error');
        $this->assertThrows(ValidationException::class, fn () => $this->accounts->update($other, ['full_name' => 'Other', 'email' => 'o@example.test', 'role' => 'superuser'], $this->admin), 'unknown role');
        $this->assertThrows(DomainException::class, fn () => $this->accounts->update($this->admin, ['full_name' => 'Me', 'email' => 'adm_one@example.test', 'role' => 'owner'], $this->admin), 'own role');
        $this->assertSame('admin', $this->accounts->find($this->admin)['role']);
    }

    public function testTheLastActiveAdminCanNeverBeDisabledOrDemoted(): void
    {
        $this->assertSame(1, $this->accounts->activeAdminCount());
        $owner = $this->user('adm_owner', 'owner');
        // Through the service (another actor) …
        $this->assertThrows(DomainException::class, fn () => $this->accounts->deactivate($this->admin, $owner), 'deactivate last admin');
        $this->assertThrows(DomainException::class, fn () => $this->accounts->changeRole($this->admin, 'owner', $owner), 'demote last admin');
        // … through the edit form …
        $this->assertThrows(DomainException::class, fn () => $this->accounts->update($this->admin, ['full_name' => 'Ad One', 'email' => 'adm_one@example.test', 'role' => 'owner'], $owner));
        // … and straight in the database (trigger).
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute('UPDATE users SET is_active = 0 WHERE id = ?', [$this->admin]), 'trigger blocks it');
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute('DELETE FROM users WHERE id = ?', [$this->admin]), 'users are never deleted');
        $this->assertSame(1, $this->accounts->activeAdminCount());

        // With a second Admin, one may be deactivated — but not the remaining one.
        $second = $this->user('adm_two', 'admin');
        $this->accounts->deactivate($this->admin, $second);
        $this->assertSame(1, $this->accounts->activeAdminCount());
        $this->assertThrows(DomainException::class, fn () => $this->accounts->deactivate($second, $owner));
        $this->assertThrows(DomainException::class, fn () => $this->accounts->deactivate($second, $second), 'nobody deactivates themselves');
        $this->accounts->activate($this->admin, $second);
        $this->assertSame(2, $this->accounts->activeAdminCount());
    }

    public function testDeactivatingSignsTheUserOutAndActivatingLetsThemBack(): void
    {
        $id = $this->user('de_user', 'finance');
        $this->signIn('de_user');
        $this->accounts->deactivate($id, $this->admin);
        $this->assertSame(0, $this->activeSessions($id));
        $this->assertFalse((new AuthService($this->db))->attempt('de_user', 'Halaman-2026-ok', '10.0.0.9')['status'] === AuthService::OK, 'cannot sign in');
        $this->accounts->activate($id, $this->admin);
        $this->assertSame(AuthService::OK, (new AuthService($this->db))->attempt('de_user', 'Halaman-2026-ok', '10.0.0.9')['status']);
        $this->assertSame(1, $this->auditCount('user.deactivated', $id));
        $this->assertSame(1, $this->auditCount('user.activated', $id));
    }

    public function testAdminPasswordResetReplacesThePasswordAndEndsSessions(): void
    {
        $id = $this->user('rp_user', 'finance');
        $this->signIn('rp_user');
        $this->db->execute('UPDATE users SET failed_login_count = 5, locked_until = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE id = ?', [$id]);
        $token = (new PasswordResetService($this->db))->issue($id, $this->admin);

        $temp = $this->accounts->resetPassword($id, $this->admin);
        $auth = new AuthService($this->db);
        $this->assertFalse($auth->attempt('rp_user', 'Halaman-2026-ok', '10.0.0.9')['status'] === AuthService::OK, 'old password no longer works');
        $this->assertSame(AuthService::OK, $auth->attempt('rp_user', $temp, '10.0.0.9')['status'], 'one-time password works (and the lock was lifted)');
        $u = $this->accounts->find($id);
        $this->assertSame(1, (int) $u['must_change_password']);
        $this->assertSame(0, $this->activeSessions($id));
        $this->assertTrue((new PasswordResetService($this->db))->findValid($token) === null, 'an earlier reset link is cancelled');
        $log = $this->db->fetch("SELECT user_id, after_json FROM audit_logs WHERE action = 'password.reset_by_admin' AND entity_id = ?", [$id]);
        $this->assertSame($this->admin, (int) $log['user_id']);
        $this->assertFalse(str_contains((string) $log['after_json'], $temp), 'the password is never written to the audit trail');
        $this->assertThrows(DomainException::class, fn () => $this->accounts->resetPassword($this->admin, $this->admin), 'own password goes through My account');
        $off = $this->user('rp_off', 'finance', false);
        $this->assertThrows(DomainException::class, fn () => $this->accounts->resetPassword($off, $this->admin), 'deactivated account');
    }

    public function testSignOutEverywhereAndOpenResetRequests(): void
    {
        $id = $this->user('so_user', 'finance');
        $this->signIn('so_user');
        $this->signIn('so_user');
        $this->assertSame(2, $this->accounts->signOutEverywhere($id, $this->admin));
        $this->assertSame(1, $this->auditCount('user.sessions_revoked', $id));

        (new PasswordResetService($this->db))->recordRequest('so_user', '10.0.0.77');
        $open = array_column($this->accounts->openResetRequests(), 'username');
        $this->assertTrue(in_array('so_user', $open, true), 'forgot-password request listed for the Admin');
        $this->accounts->resetPassword($id, $this->admin);
        $this->assertFalse(in_array('so_user', array_column($this->accounts->openResetRequests(), 'username'), true), 'gone once handled');
    }

    public function testSearchFiltersByRoleStatusAndText(): void
    {
        $this->user('sr_wh', 'warehouse');
        $off = $this->user('sr_off', 'warehouse', false);
        $this->db->execute('UPDATE users SET locked_until = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE username = ?', ['sr_wh']);
        $names = fn (array $f) => array_column($this->accounts->search($f)['data'], 'username');
        $this->assertSame(['sr_wh', 'sr_off'], $names(['role' => 'warehouse', 'q' => 'sr_']), 'active accounts first');
        $this->assertSame(['sr_off'], $names(['status' => 'inactive', 'q' => 'sr_']));
        $this->assertSame(['sr_wh'], $names(['status' => 'locked', 'q' => 'sr_']));
        $this->assertSame([], $names(['role' => 'finance', 'q' => 'sr_']));
        $this->assertSame([], $names(['q' => '%']), 'LIKE wildcards are literal');
        $this->assertTrue($off > 0);
    }

    // ---------------------------------------------------------------- permissions

    public function testPermissionsCanBeAdjustedWithinTheGuardrails(): void
    {
        $svc = new PermissionAdminService($this->db);
        $this->assertSame([], $svc->differences(), 'seeded matrix matches the brief');
        $finance = $svc->defaults()['finance'];

        $r = $svc->setRole('finance', array_merge($finance, ['reports.export']), $this->admin);
        $this->assertSame(['reports.export'], $r['granted']);
        PermissionService::clearCache();
        $finId = (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'finance'");
        $this->assertTrue(in_array('reports.export', PermissionService::forRole($finId), true), 'takes effect');
        $this->assertSame(['finance' => ['extra' => ['reports.export'], 'missing' => []]], $svc->differences());
        $log = $this->db->fetch("SELECT user_id, after_json FROM audit_logs WHERE action = 'permissions.changed' ORDER BY id DESC LIMIT 1");
        $this->assertSame($this->admin, (int) $log['user_id']);
        $this->assertSame(['role' => 'finance', 'granted' => ['reports.export']], json_decode($log['after_json'], true));

        foreach ([
            ['warehouse', 'finance.view', 'Warehouse never sees money'],
            ['warehouse', 'sales.view', 'Warehouse never sees sales'],
            ['warehouse', 'distributor_profit.view', 'Warehouse never sees profit'],
            ['owner', 'users.manage', 'Owner stays read-only on users'],
            ['finance', 'settings.manage', 'only Admin changes settings'],
            ['finance', 'no.such.permission', 'unknown code'],
        ] as [$role, $code, $why]) {
            $this->assertThrows(DomainException::class, fn () => $svc->setRole($role, array_merge($svc->defaults()[$role], [$code]), $this->admin), $why);
        }
        $this->assertThrows(DomainException::class, fn () => $svc->setRole('admin', [], $this->admin), 'Admin role is locked');
        $this->assertSame(22, count($svc->matrix()['grants']['admin']), 'Admin keeps every permission');

        $svc->setRole('warehouse', ['inventory.view'], $this->admin);
        $restore = $svc->restoreDefaults($this->admin);
        $this->assertTrue(in_array('finance:reports.export', $restore['revoked'], true));
        $this->assertTrue(in_array('warehouse:items.manage', $restore['granted'], true));
        $this->assertSame([], $svc->differences(), 'back to the brief');
    }

    // ---------------------------------------------------------------- settings

    /** @param array<string, mixed> $values key => value */
    private function form(string $group, array $values = []): array
    {
        $form = [];
        foreach (SettingsCatalog::all() as $key => $def) {
            if ($def['group'] === $group && $def['kind'] !== 'fixed') {
                $stored = SettingsService::stored()[$key]['value'] ?? '';
                $form[SettingsCatalog::field($key)] = $def['kind'] === 'methods' ? json_decode($stored, true) : $stored;
            }
        }
        foreach ($values as $k => $v) {
            $form[SettingsCatalog::field($k)] = $v;
        }
        return $form;
    }

    public function testSettingsAreValidatedSavedAndAudited(): void
    {
        $changed = SettingsService::saveGroup('company', $this->form('company', [
            'company.address' => 'Brgy. San Isidro, Padre Garcia, Batangas',
            'company.tin' => '123-456-789-000',
            'company.email' => 'Hello@Naturganic.test',
        ]), $this->admin);
        sort($changed);
        $this->assertSame(['company.address', 'company.email', 'company.tin'], $changed);
        $this->assertSame('hello@naturganic.test', SettingsService::get('company.email'));
        $log = $this->db->fetch("SELECT user_id, before_json, after_json FROM audit_logs WHERE action = 'setting.changed' AND after_json LIKE '%company.tin%'");
        $this->assertSame($this->admin, (int) $log['user_id']);
        $this->assertSame(['company.tin' => ''], json_decode($log['before_json'], true));
        $this->assertSame(['company.tin' => '123-456-789-000'], json_decode($log['after_json'], true));
        $this->assertSame([], SettingsService::saveGroup('company', $this->form('company'), $this->admin), 'saving unchanged values changes nothing');

        // Invalid values: field errors, and nothing in the group is saved.
        $bad = [
            ['security', ['security.password_min_length' => '7'], 'security.password_min_length'],
            ['security', ['security.login_max_attempts' => '0'], 'security.login_max_attempts'],
            ['company', ['company.tin' => '12345'], 'company.tin'],
            ['company', ['company.timezone' => 'Mars/Olympus'], 'company.timezone'],
            ['company', ['company.name' => '  '], 'company.name'],
            ['company', ['company.currency' => 'peso'], 'company.currency'],
            ['sales', ['sales.payment_methods' => []], 'sales.payment_methods'],
            ['sales', ['sales.payment_methods' => ['bitcoin']], 'sales.payment_methods'],
            ['sales', ['sales.max_line_discount_pct' => '120'], 'sales.max_line_discount_pct'],
            ['sales', ['sales.order_prefix' => 'so-1'], 'sales.order_prefix'],
            ['inventory', ['inventory.default_reorder_level' => '-1'], 'inventory.default_reorder_level'],
            ['receipt', ['receipt.paper_width_mm' => '72'], 'receipt.paper_width_mm'],
        ];
        foreach ($bad as [$group, $values, $field]) {
            $e = $this->assertThrows(ValidationException::class, fn () => SettingsService::saveGroup($group, $this->form($group, $values + ['company.phone' => '0917 000 0000']), $this->admin), $field);
            $this->assertTrue(isset($e->errors()[SettingsCatalog::field($field)]), "error shown on {$field}");
        }
        $this->assertSame('', (string) SettingsService::get('company.phone'), 'a failed save keeps every value in the group');

        // Fixed rules cannot be changed even by a crafted form.
        SettingsService::saveGroup('receipt', $this->form('receipt') + ['receipt__type' => 'sales_invoice', 'receipt__vat_registered' => '1'], $this->admin);
        $this->assertSame('acknowledgement', SettingsService::get('receipt.type'));
        $this->assertFalse(SettingsService::bool('receipt.vat_registered', false));
        $this->assertThrows(DomainException::class, fn () => SettingsService::saveGroup('secrets', [], $this->admin), 'unknown group');

        // Checkbox settings.
        SettingsService::saveGroup('sales', $this->form('sales', ['sales.allow_credit' => '0', 'sales.payment_methods' => ['cash', 'gcash']]), $this->admin);
        $this->assertFalse(SettingsService::bool('sales.allow_credit', true));
        $this->assertSame(['cash', 'gcash'], SettingsService::get('sales.payment_methods'));
        $this->assertSame(['cash' => 'Cash', 'gcash' => 'GCash'], \App\Services\SaleService::allowedMethods(), 'the POS offers only those');
    }

    public function testCurrencyAndTimeZoneSettingsTakeEffect(): void
    {
        SettingsService::saveGroup('company', $this->form('company', ['company.currency_symbol' => 'PHP ', 'company.timezone' => 'Asia/Singapore']), $this->admin);
        $this->assertSame('PHP1,234.50', peso('1234.5'), 'symbol from settings (trimmed)');
        $before = [Config::get('app.timezone'), date_default_timezone_get()];
        try {
            App::applyStoredSettings();
            $this->assertSame('Asia/Singapore', Config::get('app.timezone'));
            $this->assertSame('Asia/Singapore', date_default_timezone_get());
        } finally {
            Config::set('app.timezone', $before[0]);
            date_default_timezone_set($before[1]);
        }
        $this->db->execute("UPDATE system_settings SET setting_value = 'Not/AZone' WHERE setting_key = 'company.timezone'");
        SettingsService::clearCache();
        App::applyStoredSettings();
        $this->assertSame($before[0], Config::get('app.timezone'), 'an invalid stored zone is ignored');
    }

    // ---------------------------------------------------------------- pages

    public function testOwnerSeesEverythingReadOnlyAndAdminCanChangeIt(): void
    {
        $this->user('pg_owner', 'owner');
        $target = $this->user('pg_target', 'warehouse');
        $perm = new PermissionAdminService($this->db);
        $pages = function (bool $admin) use ($target, $perm): array {
            $u = $this->accounts->find($target);
            return [
                'index' => View::render('users/index', ['title' => 'Users', 'pager' => $this->accounts->search([]), 'query' => [], 'roles' => $this->accounts->roles(),
                    'requests' => [], 'canManage' => hasPermission('users.manage'), 'adminCount' => 1]),
                'show' => View::render('users/show', ['title' => 'x', 'user' => $u, 'history' => (new AuthService($this->db))->loginHistoryPage($target, []),
                    'query' => [], 'sessions' => [], 'didAudit' => [], 'aboutAudit' => [], 'canManage' => hasPermission('users.manage'), 'isSelf' => false, 'isLastAdmin' => false]),
                'perm' => View::render('users/permissions', ['title' => 'x', 'matrix' => $perm->matrix(), 'differences' => [], 'canManage' => hasPermission('users.manage')]),
                'settings' => View::render('settings/index', ['title' => 'x', 'catalog' => SettingsCatalog::all(), 'stored' => SettingsService::stored(), 'canManage' => hasPermission('settings.manage')]),
            ];
        };

        $this->signIn('pg_owner');
        $p = $pages(false);
        foreach ($p as $name => $html) {
            $this->assertContains('Read-only', $html, "{$name}: owner sees the read-only badge");
            $withoutLogout = (string) preg_replace('#<form[^>]*/logout"[^>]*>.*?</form>#s', '', $html);
            $this->assertNotContains('method="post"', $withoutLogout, "{$name}: no change forms at all");
        }
        $this->assertNotContains('Add user', $p['index']);
        $this->assertNotContains('Reset password now', $p['show']);
        $this->assertNotContains('Save security', $p['settings']);
        $this->assertNotContains('Save Finance', $p['perm']);
        $this->assertContains('Login history', $p['show']);

        $this->signIn('adm_one');
        $a = $pages(true);
        $this->assertContains('Add user', $a['index']);
        $this->assertContains('Reset password now', $a['show']);
        $this->assertContains('Create reset link', $a['show']);
        $this->assertContains('Save security', $a['settings']);
        $this->assertContains('Save Finance', $a['perm']);
        $this->assertNotContains('Save Admin', $a['perm'], 'the Admin role has no save button');
        $this->assertContains('Warehouse Staff must not see financial information.', $a['perm'], 'blocked boxes explain why');
        $this->assertNotContains('Read-only', $a['settings']);
        foreach ($a as $name => $html) {
            $this->assertNotContains('<script>', $html, "{$name}: no inline script (CSP)");
            $this->assertFalse((bool) preg_match('/\sstyle="|\son[a-z]+="/', $html), "{$name}: no inline style or handler (CSP)");
        }
        $secret = View::render('users/secret', ['title' => 'x', 'user' => $this->accounts->find($target), 'kind' => 'password', 'secret' => 'Abc-123-<b>', 'intro' => 'Give it']);
        $this->assertContains('Abc-123-&lt;b&gt;', $secret, 'secret escaped');
    }
}
