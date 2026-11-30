<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\View;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\SettingsService;
use App\Services\SupplierService;
use Tests\TestCase;
use Tests\TestDatabase;

/** Bugs found in the Phase 14 audit, each pinned by a test so it cannot return. */
final class RegressionTest extends TestCase
{
    private Database $db;
    private int $owner;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        Auth::useService(new AuthService($this->db));
        $_SESSION = [];
        $this->owner = $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'owner'"),
            'username' => 'reg_owner', 'email' => 'reg_owner@example.test', 'full_name' => 'Reg Owner',
            'password_hash' => password_hash('Halaman-2026-ok', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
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

    /** P14-1: a supplier page crashed (HTTP 500) as soon as any product listed that supplier. */
    public function testSupplierPageListsItsProductsWithCost(): void
    {
        $sup = new SupplierService($this->db);
        $sid = $sup->create(['name' => 'Reg Supplier'], $this->owner);
        (new ProductService($this->db))->create(['name' => 'Reg Product', 'supplier_id' => (string) $sid, 'cost_price' => '42.50', 'reorder_level' => '1', 'status' => 'draft'], $this->owner);
        $html = View::render('suppliers/show', ['title' => 'x', 'supplier' => $sup->find($sid), 'products' => $sup->products($sid), 'purchaseSummary' => null]);
        $this->assertContains('Reg Product', $html);
        $this->assertContains('42.50', $html);
    }

    /** P14-3: the full system check (versions, database name, record numbers) was public whenever APP_ENV was not "production". */
    public function testSystemCheckDetailsNeedSettingsPermissionOnceAnAdminExists(): void
    {
        $this->db->insert('users', ['role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'admin'"), 'username' => 'reg_admin',
            'email' => 'reg_admin@example.test', 'full_name' => 'Reg Admin', 'password_hash' => password_hash('Halaman-2026-ok', PASSWORD_BCRYPT, ['cost' => 4])]);
        $previous = Config::get('app.env');
        Config::set('app.env', 'local');
        $may = new \ReflectionMethod(\App\Controllers\HealthController::class, 'mayViewDetails');
        try {
            Database::setInstance($this->db);   // the controller reads the default connection
            $this->assertFalse($may->invoke(new \App\Controllers\HealthController()), 'anonymous, with an Admin in place: ok/fail only, even in local mode');
            $svc = Auth::service();
            $svc->login($svc->attempt('reg_owner', 'Halaman-2026-ok', '10.0.0.4')['user'], '10.0.0.4');
            Auth::forget();
            $this->assertTrue($may->invoke(new \App\Controllers\HealthController()), 'Owner (settings.view) sees the details');
        } finally {
            Config::set('app.env', $previous);
            Database::setInstance(null);
        }
    }

    /** P14-4: text that is not a date in the date filters of the audit trail and login history caused a 500. */
    public function testDateFiltersIgnoreAnythingThatIsNotADate(): void
    {
        $svc = new AuthService($this->db);
        foreach (["' OR '1'='1", '../../.env', '2026-02-30', '1; DROP TABLE users'] as $bad) {
            $page = $svc->loginHistoryPage($this->owner, ['from' => $bad, 'to' => $bad]);
            $this->assertSame(0, $page['total'], "ignored: {$bad}");
        }
        $reports = new \App\Services\ReportService($this->db);
        $this->assertThrows(\DomainException::class, fn () => $reports->audit(['from' => "1' UNION SELECT 1", 'to' => '2026-01-01']), 'last line of defence');
    }

    /** P14-5: a NUL byte in any submitted value reached PHP date functions (500). */
    public function testNulBytesAreRemovedFromEveryRequestValue(): void
    {
        $saved = [$_GET, $_POST, $_SERVER];
        try {
            $_GET = ['from' => "2026-01-01\0", 'nested' => ['a' => "x\0y"]];
            $_POST = ['name' => "Tea\0"];
            $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/x'];
            $r = \App\Core\Request::fromGlobals();
            $this->assertSame('2026-01-01', $r->query('from'));
            $this->assertSame(['a' => 'xy'], $r->query('nested'));
            $this->assertSame('Tea', $r->input('name'));
        } finally {
            [$_GET, $_POST, $_SERVER] = $saved;
        }
    }

    /** P14-2: 30 simultaneous wrong passwords were all checked and the account never locked (see tests/concurrency/login_race.php). */
    public function testFailedSignInsAreCountedOnTheLockedRow(): void
    {
        $svc = new AuthService($this->db);
        for ($i = 0; $i < 5; $i++) {
            $svc->attempt('reg_owner', 'wrong-' . $i, '10.7.0.' . $i);
        }
        $this->assertSame(AuthService::LOCKED, $svc->attempt('reg_owner', 'Halaman-2026-ok', '10.7.1.1')['status'], 'locked after 5, even with the right password');
        $this->assertSame(5, (int) $this->db->fetchValue("SELECT COUNT(*) FROM login_attempts WHERE user_id = ? AND failure_reason = 'bad_password'", [$this->owner]));
    }
}
