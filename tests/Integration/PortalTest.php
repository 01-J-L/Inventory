<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Request;
use App\Core\Router;
use App\Exceptions\HttpException;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Middleware\RoleMiddleware;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\PermissionService;
use App\Services\SettingsService;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Brief, Phase 2: separate /ownerlogin and /adminlogin, roles enforced on the
 * server for every request, no access by typing URLs, session ends if the
 * role changes, brute-force limits shared across the sign-in pages.
 */
final class PortalTest extends TestCase
{
    private const PASSWORD = 'Halaman-2026-ok';

    private Database $db;
    private AuthService $auth;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        PermissionService::clearCache();
        AuditService::useDatabase($this->db);
        AuditService::forgetActors();
        $this->auth = new AuthService($this->db);
        Auth::useService($this->auth);
        $_SESSION = [];
    }

    public function tearDown(): void
    {
        Auth::useService(null);
        SettingsService::useDatabase(null);
        PermissionService::useDatabase(null);
        AuditService::useDatabase(null);
        $_SESSION = [];
        if ($this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    private function user(string $role): string
    {
        $name = $role . '_' . bin2hex(random_bytes(3));
        $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
            'username' => $name, 'email' => $name . '@example.test', 'full_name' => 'Portal ' . $role,
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        return $name;
    }

    private function signIn(string $username, string $portal): void
    {
        $_SESSION = [];
        $r = $this->auth->attempt($username, self::PASSWORD, '10.1.1.1', 'test', $portal);
        $this->assertSame(AuthService::OK, $r['status'], "{$username} at {$portal}");
        $this->auth->login($r['user'], '10.1.1.1', 'test', $portal);
        Auth::forget();
    }

    private function router(): Router
    {
        $router = new Router();
        $router->aliasMiddleware('csrf', CsrfMiddleware::class);
        $router->aliasMiddleware('auth', AuthMiddleware::class);
        $router->aliasMiddleware('permission', PermissionMiddleware::class);
        $router->aliasMiddleware('role', RoleMiddleware::class);
        $router->globalMiddleware('csrf');
        $router->get('/owner', fn () => 'owner page')->middleware('auth', 'role:owner');
        $router->get('/admin', fn () => 'admin page')->middleware('auth', 'role:admin');
        $router->get('/users/create', fn () => 'ok')->middleware('auth', 'permission:users.manage');
        return $router;
    }

    private function status(string $path): int
    {
        try {
            return $this->router()->dispatch(new Request('GET', $path, [], []))->status();
        } catch (HttpException $e) {
            return $e->status();
        } finally {
            Auth::forget();
        }
    }

    public function testEachPortalAcceptsOnlyItsRoles(): void
    {
        $owner = $this->user('owner');
        $admin = $this->user('admin');
        $cashier = $this->user('finance');
        $warehouse = $this->user('warehouse');
        $expect = [
            // user        staff   owner   admin
            [$owner,     [false, true,  false]],
            [$admin,     [false, false, true]],
            [$cashier,   [true,  false, false]],
            [$warehouse, [true,  false, false]],
        ];
        foreach ($expect as [$u, $allowed]) {
            foreach (['staff', 'owner', 'admin'] as $i => $portal) {
                $r = $this->auth->attempt($u, self::PASSWORD, '10.1.1.' . (2 + $i), 'test', $portal);
                $this->assertSame($allowed[$i] ? AuthService::OK : AuthService::WRONG_PORTAL, $r['status'], "{$u} at {$portal}");
            }
        }
        // A wrong portal is never a success, and does not lock the account (the password was right).
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT failed_login_count FROM users WHERE username = ?', [$owner]));
        $this->assertTrue((int) $this->db->fetchValue("SELECT COUNT(*) FROM login_attempts WHERE failure_reason = 'wrong_portal'") >= 8);
    }

    public function testWrongPasswordIsCheckedBeforeThePortal(): void
    {
        $admin = $this->user('admin');
        $r = $this->auth->attempt($admin, 'Not-The-Password-1', '10.1.2.1', 'test', 'owner');
        $this->assertSame(AuthService::INVALID, $r['status'], 'no hint about the role without the right password');
        $this->assertSame(null, $r['user']);
    }

    public function testLockoutIsSharedAcrossPortals(): void
    {
        $owner = $this->user('owner');
        foreach (['staff', 'admin', 'owner', 'staff', 'admin'] as $i => $portal) {
            $this->auth->attempt($owner, "Wrong-pass-{$i}x", '10.1.3.1', 'test', $portal);
        }
        $this->assertSame(AuthService::LOCKED, $this->auth->attempt($owner, self::PASSWORD, '10.1.3.1', 'test', 'owner')['status'],
            'five guesses spread over three pages still lock the account');
    }

    public function testAdminCannotOpenOwnerPagesByUrlAndViceVersa(): void
    {
        $owner = $this->user('owner');
        $admin = $this->user('admin');

        $this->signIn($admin, 'admin');
        $this->assertSame(200, $this->status('/admin'));
        $this->assertSame(403, $this->status('/owner'), 'Admin holds every permission, but not the Owner role');
        $this->assertSame(200, $this->status('/users/create'));

        $this->signIn($owner, 'owner');
        $this->assertSame(200, $this->status('/owner'));
        $this->assertSame(403, $this->status('/admin'));
        $this->assertSame(403, $this->status('/users/create'), 'Owner is read-only on users');

        $_SESSION = [];
        Auth::forget();
        $this->assertSame(401, $this->status('/owner'), 'signed out');
        $this->assertTrue((int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'access.denied'") >= 3, 'refusals audited');
    }

    public function testRoleChangeEndsTheSignIn(): void
    {
        $owner = $this->user('owner');
        $this->signIn($owner, 'owner');
        $this->assertTrue(Auth::check());
        $financeRole = (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'finance'");
        $this->db->execute('UPDATE users SET role_id = ? WHERE username = ?', [$financeRole, $owner]);
        Auth::forget();
        $this->assertFalse(Auth::check(), 'owner portal session refused after the account became Finance');
        $this->assertSame('role_changed', Auth::failure());
        $this->assertTrue($this->db->fetchValue('SELECT revoked_at FROM user_sessions s JOIN users u ON u.id = s.user_id WHERE u.username = ? ORDER BY s.id DESC LIMIT 1', [$owner]) !== null);
    }

    public function testSignInRotatesTheSessionIdAndLogoutRevokes(): void
    {
        $admin = $this->user('admin');
        $_SESSION = [];
        $before = \App\Core\Session::id();
        $this->signIn($admin, 'admin');
        $this->assertTrue(\App\Core\Session::id() !== $before, 'new session id at sign-in (fixation)');
        $this->assertSame('admin', AuthService::currentPortal());
        $row = (int) $_SESSION['auth']['session_row_id'];
        $this->auth->logout();
        Auth::forget();
        $this->assertFalse(Auth::check());
        $this->assertTrue($this->db->fetchValue('SELECT revoked_at FROM user_sessions WHERE id = ?', [$row]) !== null);
    }

    public function testRealRouteTableGuardsTheDashboards(): void
    {
        App::setRouter(null);
        $found = [];
        foreach (App::router()->routes() as $r) {
            $found[$r->getName()] = $r->getMiddleware();
        }
        $this->assertSame(['auth', 'role:owner'], array_values(array_diff($found['owner.dashboard'], ['csrf'])));
        $this->assertSame(['auth', 'role:admin'], array_values(array_diff($found['admin.dashboard'], ['csrf'])));
        foreach (['owner.login', 'owner.login.attempt', 'admin.login', 'admin.login.attempt'] as $n) {
            $this->assertTrue(in_array('guest', $found[$n], true), "{$n} is guest-only");
        }
        $this->assertSame('/ownerlogin', App::router()->pathFor('owner.login'));
        $this->assertSame('/adminlogin', App::router()->pathFor('admin.login'));
        $this->assertTrue(strlen(Csrf::token()) >= 32);
    }
}
