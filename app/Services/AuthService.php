<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Session;

/**
 * Sign-in, lockout and session management.
 *
 * Login protections
 *  - generic "incorrect username/email or password" for both unknown accounts
 *    and wrong passwords; a password hash is checked even for unknown accounts
 *    so response timing does not reveal which usernames exist;
 *  - account lock after security.login_max_attempts failures (default 5) for
 *    security.lockout_minutes (default 15); the same limit applies to unknown
 *    usernames, so a locked message does not reveal that an account exists;
 *  - network throttle: security.ip_max_failures failures (default 20) from one
 *    IP address within the lockout window blocks further tries from it;
 *  - "account deactivated" is only shown after the correct password.
 *
 * Session protections
 *  - new session ID and new CSRF token at sign-in (fixation);
 *  - each sign-in is a user_sessions row; it can be revoked (logout, password
 *    change, deactivation, Admin action) and is checked on every request;
 *  - idle timeout (security.session_idle_minutes) and absolute lifetime
 *    (session.absolute_hours in config, default 12).
 */
final class AuthService
{
    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const LOCKED = 'locked';
    public const INACTIVE = 'inactive';
    public const THROTTLED = 'throttled';
    public const WRONG_PORTAL = 'wrong_portal';

    private const SESSION_KEY = 'auth';

    /** @var callable(): int */
    private $clock;

    private ?string $lastFailure = null;

    private static ?string $dummyHash = null;

    public function __construct(private Database $db, ?callable $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** The connection this service signs users in against (the business switcher reads businesses from it). */
    public function database(): Database
    {
        return $this->db;
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private function ts(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }

    private function maxAttempts(): int
    {
        return max(1, SettingsService::int('security.login_max_attempts', 5));
    }

    private function lockoutMinutes(): int
    {
        return max(1, SettingsService::int('security.lockout_minutes', 15));
    }

    private function ipMaxFailures(): int
    {
        return max($this->maxAttempts(), SettingsService::int('security.ip_max_failures', 20));
    }

    // ------------------------------------------------------------------
    // Sign-in portals (/login, /ownerlogin, /adminlogin)
    // ------------------------------------------------------------------

    /** @return array<string, array{label: string, route: string, home: string, roles: list<string>}> */
    public static function portals(): array
    {
        return (array) Config::get('permissions.portals', []);
    }

    /** Role codes allowed to sign in through a portal (empty for an unknown portal). @return list<string> */
    public static function portalRoles(string $portal): array
    {
        return array_values((array) (self::portals()[$portal]['roles'] ?? []));
    }

    /** The portal a role signs in through: staff, owner or admin. */
    public static function portalForRole(string $roleCode): ?string
    {
        foreach (self::portals() as $code => $p) {
            if (in_array($roleCode, (array) $p['roles'], true)) {
                return $code;
            }
        }
        return null;
    }

    /** The portal this browser signed in through, or null. */
    public static function currentPortal(): ?string
    {
        $auth = Session::get(self::SESSION_KEY);
        return is_array($auth) && is_string($auth['portal'] ?? null) ? $auth['portal'] : null;
    }

    public static function normalizeIdentifier(string $identifier): string
    {
        return mb_substr(mb_strtolower(trim($identifier)), 0, 190);
    }

    // ------------------------------------------------------------------
    // Login
    // ------------------------------------------------------------------

    /**
     * Checks credentials and applies lockout rules. Does not start a session;
     * call login() with the returned user when the status is OK.
     *
     * @return array{status: string, user: array<string, mixed>|null, retry_minutes: int}
     */
    public function attempt(string $identifier, string $password, string $ip, string $userAgent = '', ?string $portal = null): array
    {
        // $portal: 'staff', 'owner' or 'admin' restricts which roles may sign in here (null = any role: CLI and tests).
        if ($portal !== null && self::portalRoles($portal) === []) {
            throw new \InvalidArgumentException("Unknown sign-in portal: {$portal}");
        }
        $id = self::normalizeIdentifier($identifier);
        $now = $this->now();
        $windowStart = $this->ts($now - $this->lockoutMinutes() * 60);
        $result = static fn (string $s, ?array $u = null, int $retry = 0): array => ['status' => $s, 'user' => $u, 'retry_minutes' => $retry];

        if ($id === '' || $password === '') {
            return $result(self::INVALID);
        }
        if (strlen($password) > 4096) {
            $password = substr($password, 0, 4096); // keep hashing cost bounded
        }

        // 1. Network throttle
        $ipFailures = (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND success = 0 AND attempted_at >= ?',
            [$ip, $windowStart]
        );
        if ($ipFailures >= $this->ipMaxFailures()) {
            $this->recordAttempt(null, $id, $ip, $userAgent, false, 'ip_throttled');
            return $result(self::THROTTLED, null, $this->lockoutMinutes());
        }

        $user = $this->db->fetch(
            'SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1',
            [$id, $id]
        );

        // 2. Unknown account: same work and same answers as a wrong password
        if ($user === null) {
            password_verify($password, self::dummyHash());
            $failures = $this->identifierFailures($id, $windowStart);
            if ($failures >= $this->maxAttempts()) {
                $this->recordAttempt(null, $id, $ip, $userAgent, false, 'locked');
                return $result(self::LOCKED, null, $this->lockoutMinutes());
            }
            $this->recordAttempt(null, $id, $ip, $userAgent, false, 'unknown_user');
            return ($failures + 1 >= $this->maxAttempts())
                ? $result(self::LOCKED, null, $this->lockoutMinutes())
                : $result(self::INVALID);
        }

        $userId = (int) $user['id'];

        // Steps 3-6 run with the account row locked (Phase 14 fix): parallel
        // guesses for one account wait for each other, so no more than
        // security.login_max_attempts passwords are ever checked before the
        // lock, and no failure is lost to a simultaneous update.
        return $this->db->transaction(function () use ($userId, $id, $ip, $userAgent, $password, $now, $result, $portal): array {
            $user = $this->db->fetch('SELECT * FROM users WHERE id = ? FOR UPDATE', [$userId]);

            // 3. Account currently locked: do not even check the password
            if ($user['locked_until'] !== null && strtotime($user['locked_until'] . ' UTC') > $now) {
                $this->recordAttempt($userId, $id, $ip, $userAgent, false, 'locked');
                $left = (int) ceil((strtotime($user['locked_until'] . ' UTC') - $now) / 60);
                return $result(self::LOCKED, null, max(1, $left));
            }

            // 4. Wrong password
            if (!password_verify($password, (string) $user['password_hash'])) {
                $failed = (int) $user['failed_login_count'] + 1;
                if ($failed >= $this->maxAttempts()) {
                    $this->db->execute(
                        'UPDATE users SET failed_login_count = 0, locked_until = ? WHERE id = ?',
                        [$this->ts($now + $this->lockoutMinutes() * 60), $userId]
                    );
                    $this->recordAttempt($userId, $id, $ip, $userAgent, false, 'bad_password');
                    AuditService::log('account.locked', 'users', $userId, null,
                        ['minutes' => $this->lockoutMinutes(), 'after_failures' => $failed], $this->db, 0);
                    return $result(self::LOCKED, null, $this->lockoutMinutes());
                }
                $this->db->execute('UPDATE users SET failed_login_count = ? WHERE id = ?', [$failed, $userId]);
                $this->recordAttempt($userId, $id, $ip, $userAgent, false, 'bad_password');
                return $result(self::INVALID);
            }

            // 5. Right password, deactivated account
            if ((int) $user['is_active'] !== 1) {
                $this->recordAttempt($userId, $id, $ip, $userAgent, false, 'inactive');
                return $result(self::INACTIVE);
            }

            // 6. Right password, wrong sign-in page: the role is checked on the server,
            //    so an Admin cannot sign in at /ownerlogin (or the reverse) and staff
            //    cannot use either. Not a guess, so the failure counter is left alone.
            if ($portal !== null) {
                $roleCode = (string) $this->db->fetchValue('SELECT code FROM roles WHERE id = ?', [(int) $user['role_id']]);
                if (!in_array($roleCode, self::portalRoles($portal), true)) {
                    $this->recordAttempt($userId, $id, $ip, $userAgent, false, 'wrong_portal');
                    return $result(self::WRONG_PORTAL, ['portal' => self::portalForRole($roleCode)]);
                }
            }

            // 7. Success
            $updates = ['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => $this->ts($now), 'last_login_ip' => $ip];
            if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
                $updates['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            }
            $sets = implode(', ', array_map(static fn ($c) => "`{$c}` = :{$c}", array_keys($updates)));
            $this->db->execute("UPDATE users SET {$sets} WHERE id = :id", $updates + ['id' => $userId]);
            $this->recordAttempt($userId, $id, $ip, $userAgent, true, null);

            return $result(self::OK, $this->db->fetch('SELECT * FROM users WHERE id = ?', [$userId]));
        });
    }

    private function identifierFailures(string $identifier, string $windowStart): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM login_attempts
              WHERE identifier = ? AND success = 0 AND attempted_at >= ?
                AND attempted_at > COALESCE(
                    (SELECT MAX(s.attempted_at) FROM login_attempts s WHERE s.identifier = ? AND s.success = 1),
                    \'1970-01-01 00:00:00\')',
            [$identifier, $windowStart, $identifier]
        );
    }

    private function recordAttempt(?int $userId, string $identifier, string $ip, string $ua, bool $success, ?string $reason): void
    {
        $this->db->insert('login_attempts', [
            'user_id' => $userId,
            'identifier' => $identifier,
            'ip_address' => mb_substr($ip, 0, 45),
            'user_agent' => $ua === '' ? null : mb_substr($ua, 0, 255),
            'success' => $success ? 1 : 0,
            'failure_reason' => $reason,
            'attempted_at' => $this->ts($this->now()),
        ]);
        // Also in the audit trail (11.2). Failures are attributed to "system":
        // whoever typed the password is not known to be the account owner.
        AuditService::log($success ? 'auth.login_success' : 'auth.login_failed', 'users', $userId, null, [
            'identifier' => mb_substr($identifier, 0, 64),
            'ip' => mb_substr($ip, 0, 45),
            'reason' => $reason,
        ], $this->db, $success && $userId !== null ? $userId : 0);
    }

    private static function dummyHash(): string
    {
        return self::$dummyHash ??= password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    }

    // ------------------------------------------------------------------
    // Sessions
    // ------------------------------------------------------------------

    /** Starts an authenticated session for a user returned by attempt(). */
    public function login(array $user, string $ip, string $userAgent = '', ?string $portal = null): void
    {
        Session::regenerate();        // defeat session fixation
        Csrf::rotate();               // a token seen before sign-in is useless after it
        $now = $this->now();

        $rowId = $this->db->insert('user_sessions', [
            'user_id' => (int) $user['id'],
            'session_id_hash' => hash('sha256', Session::id()),
            'ip_address' => mb_substr($ip, 0, 45),
            'user_agent' => $userAgent === '' ? null : mb_substr($userAgent, 0, 255),
            'created_at' => $this->ts($now),
            'last_seen_at' => $this->ts($now),
        ]);

        Session::set(self::SESSION_KEY, [
            'user_id' => (int) $user['id'],
            'session_row_id' => $rowId,
            'login_at' => $now,
            'last_activity' => $now,
            'portal' => $portal,
        ]);
        AuditService::forgetActors();
    }

    /**
     * The signed-in user for this request, or null. Runs every check: session
     * row not revoked and bound to this session ID, account still active,
     * idle timeout, absolute lifetime. Failing any check ends the sign-in.
     *
     * @return array<string, mixed>|null user row (without password_hash) + role_code, role_name, session_row_id
     */
    public function resolveSessionUser(): ?array
    {
        $this->lastFailure = null;
        $auth = Session::get(self::SESSION_KEY);
        if (!is_array($auth) || !isset($auth['user_id'], $auth['session_row_id'])) {
            return null;
        }

        $row = $this->db->fetch(
            'SELECT u.*, r.code AS role_code, r.name AS role_name,
                    s.id AS session_row_id, s.session_id_hash, s.revoked_at, s.last_seen_at
               FROM user_sessions s
               JOIN users u ON u.id = s.user_id
               JOIN roles r ON r.id = u.role_id
              WHERE s.id = ? AND s.user_id = ?',
            [(int) $auth['session_row_id'], (int) $auth['user_id']]
        );

        $now = $this->now();
        $idle = max(1, SettingsService::int('security.session_idle_minutes', 30)) * 60;
        $absolute = max(1, (int) Config::get('session.absolute_hours', 12)) * 3600;

        $reason = match (true) {
            $row === null, $row['revoked_at'] !== null => 'revoked',
            !hash_equals((string) $row['session_id_hash'], hash('sha256', Session::id())) => 'revoked',
            (int) $row['is_active'] !== 1 => 'inactive',
            // Signed in through a portal the account's role no longer belongs to
            // (an Admin changed the role meanwhile): the sign-in ends.
            is_string($auth['portal'] ?? null) && !in_array((string) $row['role_code'], self::portalRoles($auth['portal']), true) => 'role_changed',
            ($now - (int) ($auth['last_activity'] ?? 0)) > $idle => 'expired',
            ($now - (int) ($auth['login_at'] ?? 0)) > $absolute => 'expired',
            default => null,
        };

        if ($reason !== null) {
            if ($row !== null && $row['revoked_at'] === null) {
                $this->db->execute('UPDATE user_sessions SET revoked_at = ? WHERE id = ?', [$this->ts($now), (int) $row['session_row_id']]);
            }
            Session::forget(self::SESSION_KEY);
            $this->lastFailure = $reason;
            return null;
        }

        $auth['last_activity'] = $now;
        Session::set(self::SESSION_KEY, $auth);
        if ($now - (int) strtotime($row['last_seen_at'] . ' UTC') >= 60) {
            $this->db->execute('UPDATE user_sessions SET last_seen_at = ? WHERE id = ?', [$this->ts($now), (int) $row['session_row_id']]);
        }

        unset($row['password_hash'], $row['session_id_hash'], $row['revoked_at']);
        return $row;
    }

    /** Why the last resolveSessionUser() call returned null: revoked | inactive | expired | role_changed | null. */
    public function lastFailure(): ?string
    {
        return $this->lastFailure;
    }

    public function logout(): void
    {
        $auth = Session::get(self::SESSION_KEY);
        if (is_array($auth) && isset($auth['user_id'])) {
            AuditService::log('auth.logout', 'users', (int) $auth['user_id'], null, null, $this->db, (int) $auth['user_id']);
        }
        if (is_array($auth) && isset($auth['session_row_id'])) {
            $this->db->execute(
                'UPDATE user_sessions SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL',
                [$this->ts($this->now()), (int) $auth['session_row_id']]
            );
        }
        Session::forget(self::SESSION_KEY);
        if (PHP_SAPI !== 'cli') {
            Session::destroy();
        }
    }

    public function revokeAllSessions(int $userId, ?int $exceptRowId = null): int
    {
        $sql = 'UPDATE user_sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL';
        $params = [$this->ts($this->now()), $userId];
        if ($exceptRowId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptRowId;
        }
        return $this->db->execute($sql, $params);
    }

    // ------------------------------------------------------------------
    // Password change (signed-in user)
    // ------------------------------------------------------------------

    /**
     * @return list<string> errors; empty on success
     */
    public function changePassword(int $userId, string $current, string $new, string $confirm): array
    {
        $user = $this->db->fetch('SELECT * FROM users WHERE id = ?', [$userId]);
        if ($user === null) {
            return ['Account not found.'];
        }
        if (!password_verify($current, (string) $user['password_hash'])) {
            return ['Your current password is incorrect.'];
        }
        if ($new !== $confirm) {
            return ['The new passwords do not match.'];
        }
        if (password_verify($new, (string) $user['password_hash'])) {
            return ['Choose a password different from your current one.'];
        }
        $errors = PasswordPolicy::check($new, (string) $user['username'], (string) $user['email']);
        if ($errors !== []) {
            return $errors;
        }

        $now = $this->ts($this->now());
        $auth = Session::get(self::SESSION_KEY);
        $currentRow = is_array($auth) ? (int) ($auth['session_row_id'] ?? 0) : 0;

        $this->db->transaction(function (Database $db) use ($userId, $new, $now, $currentRow): void {
            $db->execute(
                'UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = ? WHERE id = ?',
                [password_hash($new, PASSWORD_DEFAULT), $now, $userId]
            );
            $this->revokeAllSessions($userId, $currentRow ?: null);   // sign out everywhere else
            AuditService::log('password.changed', 'users', $userId, null, ['other_sessions_signed_out' => true], $db, $userId);
        });

        // New session ID for this browser too, and keep its session row bound to it.
        Session::regenerate();
        if ($currentRow > 0) {
            $this->db->execute('UPDATE user_sessions SET session_id_hash = ? WHERE id = ?', [hash('sha256', Session::id()), $currentRow]);
        }
        return [];
    }

    // ------------------------------------------------------------------
    // History for the account page
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function loginHistory(int $userId, int $limit = 20): array
    {
        return $this->db->fetchAll(
            'SELECT attempted_at, ip_address, user_agent, success, failure_reason
               FROM login_attempts WHERE user_id = ? ORDER BY attempted_at DESC, id DESC LIMIT ' . max(1, min(100, $limit)),
            [$userId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function activeSessions(int $userId): array
    {
        return $this->db->fetchAll(
            'SELECT id, ip_address, user_agent, created_at, last_seen_at
               FROM user_sessions WHERE user_id = ? AND revoked_at IS NULL ORDER BY last_seen_at DESC',
            [$userId]
        );
    }

    /**
     * One user's sign-in attempts with filters, newest first.
     *
     * @param array{result?: string, from?: string, to?: string, q?: string} $filters dates are local (Y-m-d)
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int}
     */
    public function loginHistoryPage(int $userId, array $filters, int $page = 1, int $perPage = 20, string $timezone = 'Asia/Manila'): array
    {
        $where = ['user_id = ?'];
        $params = [$userId];
        if (($filters['result'] ?? '') === 'success') {
            $where[] = 'success = 1';
        } elseif (($filters['result'] ?? '') === 'failed') {
            $where[] = 'success = 0';
        }
        $tz = new \DateTimeZone($timezone);
        $utc = new \DateTimeZone('UTC');
        foreach (['from', 'to'] as $k) {   // only real dates (Phase 14: other text caused a 500)
            $d = isset($filters[$k]) ? \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $filters[$k]) : false;
            if ($d === false || $d->format('Y-m-d') !== $filters[$k]) {
                unset($filters[$k]);
            }
        }
        if (!empty($filters['from'])) {
            $where[] = 'attempted_at >= ?';
            $params[] = (new \DateTimeImmutable($filters['from'] . ' 00:00:00', $tz))->setTimezone($utc)->format('Y-m-d H:i:s');
        }
        if (!empty($filters['to'])) {
            $where[] = 'attempted_at < ?';
            $params[] = (new \DateTimeImmutable($filters['to'] . ' 00:00:00', $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        }
        if (!empty($filters['q'])) {
            $where[] = '(ip_address LIKE ? OR user_agent LIKE ?)';
            $like = '%' . addcslashes((string) $filters['q'], '%_\\') . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM login_attempts WHERE {$sqlWhere}", $params);
        $perPage = min(100, max(5, $perPage));
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT attempted_at, ip_address, user_agent, success, failure_reason
               FROM login_attempts WHERE {$sqlWhere}
              ORDER BY attempted_at DESC, id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $lastPage];
    }
}
