<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Session;
use App\Services\AccountService;
use App\Services\AuthService;
use App\Services\PasswordResetService;
use App\Services\SettingsService;
use DomainException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 3: login, lockout, sessions, password change and reset.
 * Uses a fake clock so lockouts and timeouts can be tested without waiting.
 */
final class AuthTest extends TestCase
{
    private const PASSWORD = 'Halaman-2026-ok';

    private Database $db;

    private int $now;

    private AuthService $auth;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::clearCache();
        $_SESSION = [];
        $this->now = strtotime('2026-11-28 02:00:00 UTC');
        $this->auth = new AuthService($this->db, fn () => $this->now);
        Auth::useService($this->auth);
    }

    public function tearDown(): void
    {
        Auth::useService(null);
        $_SESSION = [];
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    private function user(string $username, string $role = 'finance', array $extra = []): int
    {
        return $this->db->insert('users', $extra + [
            'role_id' => (int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
            'username' => $username,
            'email' => $username . '@example.test',
            'full_name' => ucfirst($username) . ' Test',
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_DEFAULT),
        ]);
    }

    private function try(string $identifier, string $password, string $ip = '10.0.0.1'): array
    {
        return $this->auth->attempt($identifier, $password, $ip, 'PHPUnit-less test');
    }

    private function signIn(string $username): array
    {
        $r = $this->try($username, self::PASSWORD);
        $this->assertSame(AuthService::OK, $r['status']);
        $this->auth->login($r['user'], '10.0.0.1', 'Test Browser');
        Auth::forget();
        return $r['user'];
    }

    // ------------------------------------------------------------------
    // Sign-in and lockout
    // ------------------------------------------------------------------

    public function testSuccessfulLoginRecordsHistoryAndResetsCounters(): void
    {
        $id = $this->user('ana', 'finance', ['failed_login_count' => 3]);
        $r = $this->try('ana', self::PASSWORD);
        $this->assertSame(AuthService::OK, $r['status']);
        $row = $this->db->fetch('SELECT failed_login_count, last_login_at, last_login_ip FROM users WHERE id = ?', [$id]);
        $this->assertSame(0, (int) $row['failed_login_count']);
        $this->assertSame('2026-11-28 02:00:00', $row['last_login_at']);
        $this->assertSame('10.0.0.1', $row['last_login_ip']);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM login_attempts WHERE user_id = ? AND success = 1', [$id]));
    }

    public function testWrongPasswordAndUnknownUserGetTheSameAnswer(): void
    {
        $this->user('ben');
        $wrong = $this->try('ben', 'not-the-password1');
        $unknown = $this->try('nobody-here', 'whatever123');
        $this->assertSame(AuthService::INVALID, $wrong['status']);
        $this->assertSame(AuthService::INVALID, $unknown['status']);
        $this->assertSame(null, $wrong['user']);
        $reasons = array_column($this->db->fetchAll('SELECT failure_reason FROM login_attempts ORDER BY id'), 'failure_reason');
        $this->assertSame(['bad_password', 'unknown_user'], $reasons);
    }

    public function testAccountLocksAfterFiveFailuresAndRefusesEvenTheRightPassword(): void
    {
        $id = $this->user('carlo');
        for ($i = 1; $i <= 4; $i++) {
            $this->assertSame(AuthService::INVALID, $this->try('carlo', "wrong-pass-{$i}x")['status']);
        }
        $fifth = $this->try('carlo', 'wrong-pass-5x');
        $this->assertSame(AuthService::LOCKED, $fifth['status']);
        $this->assertSame(15, $fifth['retry_minutes']);
        $this->assertTrue($this->db->fetchValue('SELECT locked_until FROM users WHERE id = ?', [$id]) !== null);

        $right = $this->try('carlo', self::PASSWORD);
        $this->assertSame(AuthService::LOCKED, $right['status'], 'correct password refused while locked');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'account.locked' AND entity_id = ?", [$id]));
    }

    public function testLockExpiresAfterTheLockoutPeriod(): void
    {
        $this->user('dina');
        for ($i = 1; $i <= 5; $i++) {
            $this->try('dina', "wrong-pass-{$i}x");
        }
        $this->now += 14 * 60;
        $this->assertSame(AuthService::LOCKED, $this->try('dina', self::PASSWORD)['status'], 'still locked at 14 min');
        $this->now += 2 * 60;
        $this->assertSame(AuthService::OK, $this->try('dina', self::PASSWORD)['status'], 'open again after 15 min');
    }

    public function testUnknownUsernamesLockExactlyLikeRealOnes(): void
    {
        $statuses = [];
        for ($i = 1; $i <= 6; $i++) {
            $statuses[] = $this->try('ghost-user', "guess-{$i}-abc")['status'];
        }
        $this->assertSame(['invalid', 'invalid', 'invalid', 'invalid', 'locked', 'locked'], $statuses);
    }

    public function testOneNetworkIsBlockedAfterTwentyFailures(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->try("spray-{$i}", 'Password123', '203.0.113.9');   // one guess each, many usernames
        }
        $this->user('eve');
        $this->assertSame(AuthService::THROTTLED, $this->try('eve', self::PASSWORD, '203.0.113.9')['status']);
        $this->assertSame(AuthService::OK, $this->try('eve', self::PASSWORD, '198.51.100.7')['status'], 'other networks unaffected');
    }

    public function testDeactivatedAccountIsOnlyRevealedWithTheRightPassword(): void
    {
        $this->user('fe', 'finance', ['is_active' => 0, 'deactivated_at' => '2026-11-01 00:00:00']);
        $this->assertSame(AuthService::INVALID, $this->try('fe', 'wrong-pass-1x')['status']);
        $this->assertSame(AuthService::INACTIVE, $this->try('fe', self::PASSWORD)['status']);
    }

    public function testLoginWorksWithEmailInAnyCase(): void
    {
        $this->user('gina');
        $this->assertSame(AuthService::OK, $this->try('  GINA@Example.TEST ', self::PASSWORD)['status']);
        $this->assertSame(AuthService::OK, $this->try('Gina', self::PASSWORD)['status']);
    }

    public function testOutdatedPasswordHashIsUpgradedOnLogin(): void
    {
        $id = $this->user('hugo', 'finance', ['password_hash' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->try('hugo', self::PASSWORD);
        $hash = (string) $this->db->fetchValue('SELECT password_hash FROM users WHERE id = ?', [$id]);
        $this->assertFalse(password_needs_rehash($hash, PASSWORD_DEFAULT), 'stronger hash stored');
        $this->assertTrue(password_verify(self::PASSWORD, $hash));
    }

    // ------------------------------------------------------------------
    // Sessions
    // ------------------------------------------------------------------

    public function testLoginGivesANewSessionIdAndCsrfToken(): void
    {
        $this->user('ivy');
        $oldId = Session::id();
        $oldToken = Csrf::token();
        $this->signIn('ivy');
        $this->assertFalse($oldId === Session::id(), 'session id changed (fixation)');
        $this->assertFalse($oldToken === Csrf::token(), 'CSRF token rotated');
        $hash = $this->db->fetchValue('SELECT session_id_hash FROM user_sessions WHERE revoked_at IS NULL');
        $this->assertSame(hash('sha256', Session::id()), $hash, 'session row bound to the new id, stored hashed');
        $this->assertSame('ivy', Auth::user()['username']);
        $this->assertSame('finance', Auth::user()['role_code']);
        $this->assertFalse(isset(Auth::user()['password_hash']), 'hash never exposed');
    }

    public function testRevokedOrCopiedSessionIsRejected(): void
    {
        $id = $this->user('jun');
        $this->signIn('jun');
        $_SESSION['_cli_session_id'] = bin2hex(random_bytes(24)); // same session data under another id
        Auth::forget();
        $this->assertSame(null, Auth::user());
        $this->assertSame('revoked', Auth::failure());

        $this->signIn('jun');
        $this->auth->revokeAllSessions($id);
        Auth::forget();
        $this->assertSame(null, Auth::user());
    }

    public function testIdleTimeoutAndAbsoluteLifetime(): void
    {
        $this->user('kim');
        $this->signIn('kim');
        $this->now += 29 * 60;
        Auth::forget();
        $this->assertTrue(Auth::check(), 'active at 29 idle minutes');
        $this->now += 31 * 60;
        Auth::forget();
        $this->assertFalse(Auth::check(), 'signed out after 31 idle minutes');
        $this->assertSame('expired', Auth::failure());

        $this->signIn('kim');
        for ($i = 0; $i < 30; $i++) {      // stay active every 25 minutes for 12.5 hours
            $this->now += 25 * 60;
            Auth::forget();
            if (!Auth::check()) {
                break;
            }
        }
        $this->assertSame('expired', Auth::failure(), 'absolute 12-hour limit applies even when active');
        $this->assertTrue($i >= 28 && $i <= 29, "ended after about 12 hours (step {$i})");
    }

    public function testDeactivationSignsTheUserOutImmediately(): void
    {
        $this->user('lea', 'admin');            // a second Admin keeps the last-Admin rule satisfied
        $id = $this->user('leo', 'finance');
        $this->signIn('leo');
        (new AccountService($this->db))->deactivate($id);
        Auth::forget();
        $this->assertSame(null, Auth::user());
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'user.deactivated' AND entity_id = ?", [$id]));
        $this->assertSame(AuthService::INACTIVE, $this->try('leo', self::PASSWORD)['status']);

        (new AccountService($this->db))->activate($id);
        $this->assertSame(AuthService::OK, $this->try('leo', self::PASSWORD)['status']);
    }

    public function testLastAdminAndSelfDeactivationAreRefused(): void
    {
        $admin = $this->user('mara', 'admin');
        $e = $this->assertThrows(DomainException::class, fn () => (new AccountService($this->db))->deactivate($admin));
        $this->assertContains('last active Admin', $e->getMessage());
        $other = $this->user('mario', 'admin');
        $this->assertThrows(DomainException::class, fn () => (new AccountService($this->db))->deactivate($other, $other));
    }

    public function testUnlockClearsTheLock(): void
    {
        $id = $this->user('nina');
        for ($i = 1; $i <= 5; $i++) {
            $this->try('nina', "wrong-pass-{$i}x");
        }
        (new AccountService($this->db))->unlock($id);
        $this->assertSame(AuthService::OK, $this->try('nina', self::PASSWORD)['status']);
    }

    public function testLogoutRevokesTheSessionRow(): void
    {
        $this->user('omar');
        $this->signIn('omar');
        $this->auth->logout();
        Auth::forget();
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM user_sessions WHERE revoked_at IS NULL'));
        $this->assertFalse(Auth::check());
    }

    // ------------------------------------------------------------------
    // Password change
    // ------------------------------------------------------------------

    public function testPasswordChangeRules(): void
    {
        $id = $this->user('pia', 'finance', ['must_change_password' => 1]);
        $this->assertSame(['Your current password is incorrect.'], $this->auth->changePassword($id, 'nope', 'Bagong-Pass-77', 'Bagong-Pass-77'));
        $this->assertSame(['The new passwords do not match.'], $this->auth->changePassword($id, self::PASSWORD, 'Bagong-Pass-77', 'Bagong-Pass-78'));
        $this->assertSame(['Choose a password different from your current one.'], $this->auth->changePassword($id, self::PASSWORD, self::PASSWORD, self::PASSWORD));
        $this->assertTrue($this->auth->changePassword($id, self::PASSWORD, 'short1', 'short1') !== [], 'too short');
        $this->assertTrue($this->auth->changePassword($id, self::PASSWORD, 'pia-is-great-2026', 'pia-is-great-2026') !== [], 'contains username');
    }

    public function testPasswordChangeSignsOutOtherSessionsButKeepsThisOne(): void
    {
        $id = $this->user('quin', 'finance', ['must_change_password' => 1]);
        $this->signIn('quin');                       // "other device"
        $otherSession = $_SESSION;
        $_SESSION = [];
        $this->signIn('quin');                       // this device
        $idBefore = Session::id();

        $this->assertSame([], $this->auth->changePassword($id, self::PASSWORD, 'Bagong-Pass-77', 'Bagong-Pass-77'));
        Auth::forget();
        $this->assertTrue(Auth::check(), 'this device stays signed in');
        $this->assertFalse($idBefore === Session::id(), 'session id regenerated');
        $this->assertSame(0, (int) Auth::user()['must_change_password']);

        $_SESSION = $otherSession;
        Auth::forget();
        $this->assertFalse(Auth::check(), 'the other device is signed out');

        $this->assertSame(AuthService::OK, $this->try('quin', 'Bagong-Pass-77')['status']);
    }

    // ------------------------------------------------------------------
    // Password reset
    // ------------------------------------------------------------------

    public function testResetLinkIsHashedSingleUseAndExpires(): void
    {
        $id = $this->user('rosa');
        $resets = new PasswordResetService($this->db, fn () => $this->now);
        $token = $resets->issue($id);
        $this->assertSame(64, strlen($token));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM password_resets WHERE token_hash = ?', [$token]), 'raw token not stored');
        $this->assertTrue($resets->findValid($token) !== null);

        $this->assertTrue($resets->reset($token, 'weak', 'weak') !== [], 'policy applies');
        $this->assertSame([], $resets->reset($token, 'Bagong-Pass-77', 'Bagong-Pass-77'));
        $this->assertTrue($resets->reset($token, 'Another-Pass-88', 'Another-Pass-88') !== [], 'second use refused');

        $expiring = $resets->issue($id);
        $this->now += 31 * 60;
        $this->assertSame(null, $resets->findValid($expiring), 'self-service link expires after 30 minutes');
    }

    public function testNewLinkCancelsTheOlderOne(): void
    {
        $id = $this->user('sam');
        $resets = new PasswordResetService($this->db, fn () => $this->now);
        $first = $resets->issue($id);
        $second = $resets->issue($id);
        $this->assertSame(null, $resets->findValid($first));
        $this->assertTrue($resets->findValid($second) !== null);
        $this->assertSame(null, $resets->findValid('not-a-token'));
        $this->assertSame(null, $resets->findValid(str_repeat('a', 64)));
    }

    public function testResetUnlocksAndSignsOutEverywhere(): void
    {
        $id = $this->user('tess');
        $this->signIn('tess');
        for ($i = 1; $i <= 5; $i++) {
            $this->try('tess', "wrong-pass-{$i}x");
        }
        $resets = new PasswordResetService($this->db, fn () => $this->now);
        $this->assertSame([], $resets->reset($resets->issue($id, null), 'Bagong-Pass-77', 'Bagong-Pass-77'));
        Auth::forget();
        $this->assertFalse(Auth::check(), 'old session signed out');
        $this->assertSame(AuthService::OK, $this->try('tess', 'Bagong-Pass-77')['status'], 'lock cleared by reset');

        $audit = implode(' ', array_column($this->db->fetchAll('SELECT COALESCE(after_json, "") AS j FROM audit_logs'), 'j'));
        $this->assertNotContains('Bagong-Pass-77', $audit, 'no password in the audit trail');
    }

    public function testResetIsRefusedForDeactivatedAccounts(): void
    {
        $this->user('uma', 'admin');
        $id = $this->user('ulysses');
        $resets = new PasswordResetService($this->db, fn () => $this->now);
        $token = $resets->issue($id);
        (new AccountService($this->db))->deactivate($id);
        $this->assertSame(null, $resets->findValid($token));
        $this->assertThrows(\RuntimeException::class, fn () => $resets->issue($id));
    }

    public function testForgotPasswordRequestsAreRecordedWithoutRevealingAndRateLimited(): void
    {
        $this->user('vic');
        $resets = new PasswordResetService($this->db, fn () => $this->now);
        $resets->recordRequest('vic', '10.9.9.9');
        $resets->recordRequest('no-such-user', '10.9.9.9');
        $rows = $this->db->fetchAll("SELECT entity_id, after_json FROM audit_logs WHERE action = 'password_reset.requested' ORDER BY id");
        $this->assertSame(2, count($rows));
        $this->assertTrue($rows[0]['entity_id'] !== null && $rows[1]['entity_id'] === null);
        for ($i = 0; $i < 10; $i++) {
            $resets->recordRequest('vic', '10.9.9.9');
        }
        $this->assertSame(5, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'password_reset.requested'"), 'capped at 5 per 15 minutes per address');
    }
}
