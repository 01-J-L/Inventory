<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\ErrorHandler;
use App\Core\Request;
use App\Core\Router;
use App\Exceptions\HttpException;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AccountService;
use App\Services\AuthService;
use App\Services\PermissionService;
use App\Services\SettingsService;
use DomainException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 4 completion test: every role against every module of the brief's
 * permission matrix, enforced on the server.
 */
final class RbacTest extends TestCase
{
    /**
     * The matrix exactly as written in the project brief (section 4.1).
     * Read-Only = 'read', Full Access / Yes = 'full', No = 'none'.
     */
    private const BRIEF = [
        //                       Warehouse  Finance  Owner    Admin
        'inventory'          => ['read',   'read',  'full',  'full'],   // Inventory Summary (View Stock)
        'items'              => ['full',   'read',  'full',  'full'],   // Register / Edit Items ("Yes" for Warehouse)
        'purchases'          => ['full',   'read',  'full',  'full'],   // Stock-In / Purchase Entry
        'sales'              => ['none',   'full',  'full',  'full'],   // Create Sales Orders
        'distributor_profit' => ['none',   'read',  'full',  'full'],   // Distributor Profit Visibility
        'finance'            => ['none',   'full',  'full',  'full'],   // Expense & Funds Management
        'reports'            => ['none',   'read',  'full',  'full'],   // Financial & Audit Reports
        'admin'              => ['none',   'none',  'read',  'full'],   // User Management & System Settings
    ];

    private const ROLES = ['warehouse', 'finance', 'owner', 'admin'];

    private const PASSWORD = 'Halaman-2026-ok';

    private Database $db;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        \App\Services\AuditService::useDatabase($this->db);
        Auth::useService(new AuthService($this->db));
        $_SESSION = [];
    }

    public function tearDown(): void
    {
        Auth::useService(null);
        PermissionService::useDatabase(null);
        \App\Services\AuditService::useDatabase(null);
        $_SESSION = [];
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    private function makeUser(string $username, string $role): int
    {
        return $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
            'username' => $username,
            'email' => $username . '@example.test',
            'full_name' => 'Test ' . $username,
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
    }

    private function signInAs(string $username): void
    {
        $_SESSION = [];
        $service = Auth::service();
        $r = $service->attempt($username, self::PASSWORD, '10.0.0.1');
        $this->assertSame(AuthService::OK, $r['status'], "sign in {$username}");
        $service->login($r['user'], '10.0.0.1');
        Auth::forget();
    }

    /** @return list<string> permission codes of a role in the database */
    private function codesOf(string $role): array
    {
        PermissionService::clearCache();
        return PermissionService::forRole((int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]));
    }

    /**
     * Router with one probe route per permission code, guarded exactly like real
     * routes: global CSRF, then 'auth', then 'permission:<code>'.
     */
    private function probeRouter(): Router
    {
        $router = new Router();
        $router->aliasMiddleware('csrf', CsrfMiddleware::class);
        $router->aliasMiddleware('auth', AuthMiddleware::class);
        $router->aliasMiddleware('permission', PermissionMiddleware::class);
        $router->globalMiddleware('csrf');
        foreach (array_keys(Config::get('permissions.permissions')) as $code) {
            $router->get('/probe/' . $code, fn () => 'ok')->middleware('auth', 'permission:' . $code);
            $router->post('/probe/' . $code, fn () => 'ok')->middleware('auth', 'permission:' . $code);
        }
        return $router;
    }

    /** 200 if allowed, otherwise the HttpException status (401/403/419). */
    private function call(Router $router, string $method, string $path, array $params = []): int
    {
        $body = $method === 'POST' ? $params + ['_token' => Csrf::token()] : [];
        $query = $method === 'GET' ? $params : [];
        try {
            return $router->dispatch(new Request($method, $path, $query, $body))->status();
        } catch (HttpException $e) {
            return $e->status();
        } finally {
            Auth::forget();
        }
    }

    // ------------------------------------------------------------------

    public function testPermissionMatrixInTheDatabaseMatchesTheBriefExactly(): void
    {
        $this->assertSame(array_keys(self::BRIEF), array_keys(Config::get('permissions.modules')), 'config modules = brief rows');
        $mismatches = [];
        foreach (self::ROLES as $i => $role) {
            $codes = $this->codesOf($role);
            foreach (self::BRIEF as $module => $levels) {
                $actual = PermissionService::moduleLevel($module, $codes);
                if ($actual !== $levels[$i]) {
                    $mismatches[] = "{$role} / {$module}: brief says {$levels[$i]}, database gives {$actual}";
                }
            }
        }
        $this->assertSame([], $mismatches);
    }

    public function testEveryRoleAgainstEveryModuleThroughTheMiddleware(): void
    {
        $router = $this->probeRouter();
        $modules = Config::get('permissions.modules');
        $checks = 0;
        $failures = [];

        foreach (self::ROLES as $i => $role) {
            $this->makeUser("probe_{$role}", $role);
            $this->signInAs("probe_{$role}");

            foreach (self::BRIEF as $module => $levels) {
                $level = $levels[$i];
                foreach ($modules[$module]['read'] as $code) {
                    $expected = $level === 'none' ? 403 : 200;
                    foreach (['GET', 'POST'] as $method) {
                        $got = $this->call($router, $method, '/probe/' . $code);
                        $checks++;
                        if ($got !== $expected) {
                            $failures[] = "{$role} {$method} {$code} ({$module}={$level}): expected {$expected}, got {$got}";
                        }
                    }
                }
                foreach ($modules[$module]['manage'] as $code) {
                    $expected = $level === 'full' ? 200 : 403;
                    foreach (['GET', 'POST'] as $method) {
                        $got = $this->call($router, $method, '/probe/' . $code);
                        $checks++;
                        if ($got !== $expected) {
                            $failures[] = "{$role} {$method} {$code} ({$module}={$level}): expected {$expected}, got {$got}";
                        }
                    }
                }
            }
        }
        $this->assertSame([], $failures);
        $this->assertSame(160, $checks, '4 roles x 20 module codes x GET/POST');
    }

    public function testVoidingASaleIsOwnerAndAdminOnly(): void
    {
        $router = $this->probeRouter();
        $expected = ['warehouse' => 403, 'finance' => 403, 'owner' => 200, 'admin' => 200];
        foreach ($expected as $role => $status) {
            $this->makeUser("void_{$role}", $role);
            $this->signInAs("void_{$role}");
            $this->assertSame($status, $this->call($router, 'POST', '/probe/sales.void'), "{$role} voiding");
        }
    }

    public function testSignedOutVisitorsAreStoppedBeforeAnyPermissionCheck(): void
    {
        $router = $this->probeRouter();
        foreach (['sales.create', 'users.manage', 'inventory.view'] as $code) {
            $this->assertSame(401, $this->call($router, 'GET', '/probe/' . $code), "GET {$code}");
        }
        // A forged POST without a CSRF token is refused before anything else runs.
        $e = $this->assertThrows(HttpException::class, fn () => $router->dispatch(new Request('POST', '/probe/sales.create', [], [])));
        $this->assertSame(419, $e->status());
    }

    public function testRequestParametersCannotGrantAccess(): void
    {
        $router = $this->probeRouter();
        $this->makeUser('tamper', 'warehouse');
        $this->signInAs('tamper');
        $forged = ['role' => 'admin', 'role_id' => 4, 'role_code' => 'admin', 'permission' => 'users.manage', 'is_admin' => 1];
        $this->assertSame(403, $this->call($router, 'GET', '/probe/users.manage', $forged));
        $this->assertSame(403, $this->call($router, 'POST', '/probe/users.manage', $forged));
        $this->assertSame(403, $this->call($router, 'POST', '/probe/finance.manage', $forged));
    }

    public function testEditingTheSessionCannotSwitchToAnotherUser(): void
    {
        $adminId = $this->makeUser('real_admin', 'admin');
        $this->makeUser('sneaky', 'warehouse');
        $this->signInAs('sneaky');
        $_SESSION['auth']['user_id'] = $adminId;        // keep the session row, claim the admin's id
        Auth::forget();
        $this->assertSame(null, Auth::user());
        $this->assertSame(401, $this->call($this->probeRouter(), 'GET', '/probe/users.manage'));
    }

    public function testRoleIsReadFromTheDatabaseOnEveryRequest(): void
    {
        $router = $this->probeRouter();
        $id = $this->makeUser('mover', 'finance');
        $this->signInAs('mover');
        $this->assertSame(200, $this->call($router, 'POST', '/probe/sales.create'));
        // A role change made elsewhere (e.g. directly in the database) applies on the very next request.
        $this->db->execute("UPDATE users SET role_id = (SELECT id FROM roles WHERE code = 'warehouse') WHERE id = ?", [$id]);
        $this->assertSame(403, $this->call($router, 'POST', '/probe/sales.create'));
        $this->assertSame(200, $this->call($router, 'POST', '/probe/purchases.manage'));
    }

    public function testChangingARoleThroughTheAppEndsTheUsersSessions(): void
    {
        $this->makeUser('boss', 'admin');
        $id = $this->makeUser('promoted', 'warehouse');
        $this->signInAs('promoted');
        (new AccountService($this->db))->changeRole($id, 'finance');
        Auth::forget();
        $this->assertFalse(Auth::check(), 'must sign in again under the new role');
        $this->signInAs('promoted');
        $this->assertTrue(hasPermission('sales.create'));
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'user.role_changed' AND entity_id = ?", [$id]));
    }

    public function testRoleChangeGuards(): void
    {
        $admin = $this->makeUser('solo', 'admin');
        $accounts = new AccountService($this->db);
        $e = $this->assertThrows(DomainException::class, fn () => $accounts->changeRole($admin, 'owner'));
        $this->assertContains('last active Admin', $e->getMessage());
        $other = $this->makeUser('other_admin', 'admin');
        $this->assertThrows(DomainException::class, fn () => $accounts->changeRole($other, 'owner', $other), 'own role');
        $this->assertThrows(DomainException::class, fn () => $accounts->changeRole($other, 'superuser'), 'unknown role');
    }

    public function testCreatingAUserGivesAOneTimePassword(): void
    {
        $accounts = new AccountService($this->db);
        $made = $accounts->create('newstaff', 'warehouse', 'New Staff', 'New.Staff@Example.test');
        $row = $this->db->fetch('SELECT * FROM users WHERE id = ?', [$made['id']]);
        $this->assertSame('new.staff@example.test', $row['email'], 'stored lower-case');
        $this->assertSame(1, (int) $row['must_change_password']);
        $this->assertTrue(password_verify($made['password'], $row['password_hash']));
        $this->assertThrows(DomainException::class, fn () => $accounts->create('newstaff', 'finance', 'Dup', 'dup@example.test'), 'duplicate username');
        $this->assertThrows(DomainException::class, fn () => $accounts->create('x y', 'finance', 'Bad', 'bad@example.test'), 'invalid username');
        $this->assertThrows(DomainException::class, fn () => $accounts->create('godmode', 'superuser', 'Bad', 'g@example.test'), 'invalid role');
    }

    public function testDenialsAreWrittenToTheAuditTrail(): void
    {
        $id = $this->makeUser('nosy', 'warehouse');
        $this->signInAs('nosy');
        $this->call($this->probeRouter(), 'GET', '/probe/finance.view');
        $row = $this->db->fetch("SELECT user_id, after_json FROM audit_logs WHERE action = 'access.denied' ORDER BY id DESC LIMIT 1");
        $this->assertSame($id, (int) $row['user_id']);
        $this->assertContains('finance.view', (string) $row['after_json']);
    }

    public function testHelpers(): void
    {
        $this->assertFalse(hasRole('admin'), 'signed out');
        $this->assertFalse(hasPermission('items.view'), 'signed out');
        $this->assertThrows(HttpException::class, fn () => requirePermission('items.view'));

        $this->makeUser('helen', 'owner');
        $this->signInAs('helen');
        $this->assertTrue(isLoggedIn());
        $this->assertTrue(hasRole('owner'));
        $this->assertTrue(hasRole('admin', 'owner'));
        $this->assertFalse(hasRole('admin'));
        $this->assertTrue(hasPermission('users.view'));
        $this->assertFalse(hasPermission('users.manage'));
        $this->assertTrue(hasAnyPermission('users.manage', 'settings.view'));
        $this->assertSame('helen', requirePermission('sales.void')['username']);
        $e = $this->assertThrows(HttpException::class, fn () => requirePermission('settings.manage'));
        $this->assertSame(403, $e->status());
        $this->assertSame('read', moduleLevel('admin'));
        $this->assertSame('full', moduleLevel('sales'));
    }

    public function testRefusalsAreAFriendlyPageOrJson(): void
    {
        $e = new HttpException(403, 'You do not have permission to open this page or perform this action.');
        $json = ErrorHandler::render($e, new Request('GET', '/x', [], [], ['HTTP_ACCEPT' => 'application/json']));
        $this->assertSame(403, $json->status());
        $this->assertContains('"status":403', $json->body());
    }

    public function testWarehouseCannotReachAnyMoneyOrProfitPermission(): void
    {
        $codes = $this->codesOf('warehouse');
        foreach ($codes as $code) {
            $this->assertFalse((bool) preg_match('/^(sales|finance|reports|audit|distributor|users|settings)\./', $code), "warehouse has {$code}");
        }
        $this->assertSame(['import.run', 'inventory.view', 'items.manage', 'items.view', 'purchases.manage', 'purchases.view'], $codes);
    }
}
