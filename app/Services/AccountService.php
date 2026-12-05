<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use DomainException;
use PDOException;

/**
 * User accounts: create, edit, role, activation, unlocking and password
 * resets. Used by User Management (Phase 12) and bin/user.php.
 *
 *  - deactivating signs the user out of every session immediately;
 *  - the database refuses to deactivate the last active Admin;
 *  - every change is written to the audit trail.
 */
final class AccountService
{
    public function __construct(private Database $db)
    {
    }

    /** @return array<string, mixed> */
    private function user(int $userId): array
    {
        return $this->db->fetch('SELECT id, username, is_active, locked_until FROM users WHERE id = ?', [$userId])
            ?? throw new DomainException('Account not found.');
    }

    /**
     * Locks every active Admin row, then refuses if $userId is the only one.
     * The lock makes two Admins deactivating each other at the same moment
     * wait for each other, so one of them is always left (the database
     * trigger is the second line of defence).
     */
    private function guardLastAdmin(Database $db, int $userId): void
    {
        $admins = array_map('intval', array_column($db->fetchAll(
            "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id
              WHERE r.code = 'admin' AND u.is_active = 1 ORDER BY u.id FOR UPDATE"
        ), 'id'));
        if (in_array($userId, $admins, true) && count($admins) === 1) {
            throw new DomainException('This is the last active Admin. Create or activate another Admin first.');
        }
    }

    public function deactivate(int $userId, ?int $actorId = null): void
    {
        $user = $this->user($userId);
        if ((int) $user['is_active'] === 0) {
            return;
        }
        if ($actorId !== null && $actorId === $userId) {
            throw new DomainException('You cannot deactivate your own account.');
        }
        try {
            $this->db->transaction(function (Database $db) use ($userId, $actorId): void {
                $this->guardLastAdmin($db, $userId);
                $db->execute('UPDATE users SET is_active = 0, deactivated_at = UTC_TIMESTAMP() WHERE id = ?', [$userId]);
                (new AuthService($db))->revokeAllSessions($userId);
                AuditService::log('user.deactivated', 'users', $userId, ['is_active' => 1], ['is_active' => 0], $db, $actorId ?? 0);
            });
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'last active Admin')) {
                throw new DomainException('This is the last active Admin. Create or activate another Admin first.');
            }
            throw $e;
        }
    }

    public function activate(int $userId, ?int $actorId = null): void
    {
        $user = $this->user($userId);
        if ((int) $user['is_active'] === 1) {
            return;
        }
        $this->db->transaction(function (Database $db) use ($userId, $actorId): void {
            $db->execute(
                'UPDATE users SET is_active = 1, deactivated_at = NULL, failed_login_count = 0, locked_until = NULL WHERE id = ?',
                [$userId]
            );
            AuditService::log('user.activated', 'users', $userId, ['is_active' => 0], ['is_active' => 1], $db, $actorId ?? 0);
        });
    }

    public function unlock(int $userId, ?int $actorId = null): void
    {
        $this->user($userId);
        $this->db->transaction(function (Database $db) use ($userId, $actorId): void {
            $db->execute('UPDATE users SET failed_login_count = 0, locked_until = NULL WHERE id = ?', [$userId]);
            AuditService::log('user.unlocked', 'users', $userId, null, ['locked_until' => null], $db, $actorId ?? 0);
        });
    }

    /**
     * Creates an account with a one-time password that must be changed at
     * first sign-in. Returns the new id and the one-time password (shown once).
     *
     * @return array{id: int, password: string}
     */
    public function create(string $username, string $roleCode, string $fullName, string $email, ?int $actorId = null, ?int $businessId = null): array
    {
        $businessId ??= \App\Core\Business::id() ?? \App\Core\Business::MAIN;
        if (!$this->db->fetchValue('SELECT 1 FROM businesses WHERE id = ? AND is_active = 1', [$businessId])) {
            throw new DomainException('Choose the business this user works in.');
        }
        $v = \App\Core\Validator::make(
            ['username' => $username, 'full_name' => $fullName, 'email' => $email, 'role' => $roleCode],
            [
                'username' => 'required|alpha_dash|min:3|max:50',
                'full_name' => 'required|string|min:2|max:120',
                'email' => 'required|email|max:190',
                'role' => 'required|in:warehouse,finance,owner,admin',
            ],
            ['full_name' => 'Full name', 'role' => 'Role']
        );
        if ($v->fails()) {
            throw new DomainException(implode(' ', array_merge(...array_values($v->errors()))));
        }
        $taken = (int) $this->db->fetchValue('SELECT COUNT(*) FROM users WHERE username = ? OR email = ?', [$username, strtolower($email)]);
        if ($taken > 0) {
            throw new DomainException('That username or email is already used by another account.');
        }

        $password = AdminSetupService::generatePassword(16);
        $id = $this->db->transaction(function (Database $db) use ($username, $roleCode, $fullName, $email, $password, $actorId, $businessId): int {
            $id = $db->insert('users', [
                'role_id' => (int) $db->fetchValue('SELECT id FROM roles WHERE code = ?', [$roleCode]),
                'business_id' => $businessId,
                'username' => $username,
                'email' => strtolower($email),
                'full_name' => trim($fullName),
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'must_change_password' => 1,
                'created_by' => $actorId,
            ]);
            AuditService::log('user.created', 'users', $id, null,
                ['username' => $username, 'role' => $roleCode, 'email' => strtolower($email), 'business_id' => $businessId], $db, $actorId ?? 0);
            return $id;
        });
        return ['id' => $id, 'password' => $password];
    }

    /**
     * Moves a user to another role. Their sessions are ended so they sign in
     * again under the new role (privilege change = fresh session).
     */
    public function changeRole(int $userId, string $roleCode, ?int $actorId = null): void
    {
        $user = $this->db->fetch('SELECT u.id, r.code AS role FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$userId])
            ?? throw new DomainException('Account not found.');
        $roleId = $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$roleCode]);
        if ($roleId === null) {
            throw new DomainException("Unknown role: {$roleCode}");
        }
        if ($user['role'] === $roleCode) {
            return;
        }
        if ($actorId !== null && $actorId === $userId) {
            throw new DomainException('You cannot change your own role.');
        }
        try {
            $this->db->transaction(function (Database $db) use ($userId, $roleId, $user, $roleCode, $actorId): void {
                $this->guardLastAdmin($db, $userId);
                $db->execute('UPDATE users SET role_id = ? WHERE id = ?', [(int) $roleId, $userId]);
                (new AuthService($db))->revokeAllSessions($userId);
                AuditService::log('user.role_changed', 'users', $userId, ['role' => $user['role']], ['role' => $roleCode], $db, $actorId ?? 0);
            });
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'last active Admin')) {
                throw new DomainException('This is the last active Admin. Create or activate another Admin first.');
            }
            throw $e;
        }
    }

    // ------------------------------------------------------------------
    // Phase 12: listing, editing and resets for User Management
    // ------------------------------------------------------------------

    public const STATUSES = ['active' => 'Active', 'inactive' => 'Deactivated', 'locked' => 'Locked', 'must_change' => 'Must change password'];

    /**
     * @param array{q?: string, role?: string, status?: string} $f
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int}
     */
    public function search(array $f, int $page = 1, int $perPage = 25): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (!empty($f['q'])) {
            $where[] = '(u.username LIKE ? OR u.full_name LIKE ? OR u.email LIKE ?)';
            $like = '%' . addcslashes((string) $f['q'], '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }
        if (!empty($f['role'])) {
            $where[] = 'r.code = ?';
            $params[] = $f['role'];
        }
        match ($f['status'] ?? '') {
            'active' => $where[] = 'u.is_active = 1',
            'inactive' => $where[] = 'u.is_active = 0',
            'locked' => $where[] = 'u.locked_until > UTC_TIMESTAMP()',
            'must_change' => $where[] = 'u.must_change_password = 1 AND u.is_active = 1',
            default => null,
        };
        $sqlWhere = implode(' AND ', $where);
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id WHERE {$sqlWhere}", $params);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT u.id, u.username, u.full_name, u.email, u.is_active, u.must_change_password, u.locked_until,
                    u.last_login_at, u.created_at, r.code AS role, r.name AS role_name
               FROM users u JOIN roles r ON r.id = u.role_id
              WHERE {$sqlWhere}
              ORDER BY u.is_active DESC, u.full_name, u.id LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $lastPage];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch(
            'SELECT u.id, u.username, u.full_name, u.email, u.is_active, u.must_change_password, u.locked_until,
                    u.failed_login_count, u.last_login_at, u.last_login_ip, u.password_changed_at, u.deactivated_at,
                    u.created_at, u.updated_at, u.business_id, b.code AS business_code,
                    r.code AS role, r.name AS role_name, c.full_name AS created_by_name
               FROM users u JOIN roles r ON r.id = u.role_id LEFT JOIN users c ON c.id = u.created_by
               LEFT JOIN businesses b ON b.id = u.business_id
              WHERE u.id = ?',
            [$id]
        );
    }

    /** @return array<string, string> role code => name */
    public function roles(): array
    {
        return array_column($this->db->fetchAll('SELECT code, name FROM roles ORDER BY id'), 'name', 'code');
    }

    public function activeAdminCount(): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id WHERE r.code = 'admin' AND u.is_active = 1");
    }

    /**
     * Edits name, email and role. The username never changes: it identifies
     * the person in the audit trail. A role change ends the user's sessions.
     *
     * @param array<string, mixed> $input
     */
    public function update(int $userId, array $input, int $actorId): void
    {
        $user = $this->find($userId) ?? throw new DomainException('Account not found.');
        $v = \App\Core\Validator::make($input, [
            'full_name' => 'required|string|min:2|max:120',
            'email' => 'required|email|max:190',
            'role' => 'required|in:' . implode(',', array_keys($this->roles())),
        ], ['full_name' => 'Full name', 'role' => 'Role']);
        if ($v->fails()) {
            throw new \App\Exceptions\ValidationException($v->errors(), $input);
        }
        $fullName = trim((string) $input['full_name']);
        $email = strtolower(trim((string) $input['email']));
        $role = (string) $input['role'];
        if ((int) $this->db->fetchValue('SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?', [$email, $userId]) > 0) {
            throw new \App\Exceptions\ValidationException(['email' => ['Another account already uses this email.']], $input);
        }
        $business = (int) ($user['business_id'] ?? \App\Core\Business::MAIN);
        if (isset($input['business_id']) && (string) $input['business_id'] !== '') {
            $raw = (string) $input['business_id'];
            if (!ctype_digit($raw) || !$this->db->fetchValue('SELECT 1 FROM businesses WHERE id = ? AND is_active = 1', [(int) $raw])) {
                throw new \App\Exceptions\ValidationException(['business_id' => ['Choose MAIN or KMB.']], $input);
            }
            $business = (int) $raw;
        }
        $this->db->transaction(function (Database $db) use ($user, $userId, $fullName, $email, $role, $actorId, $business): void {
            if ($business !== (int) ($user['business_id'] ?? 0)) {
                // Staff work only in their home business; the change applies on their next click.
                $db->execute('UPDATE users SET business_id = ? WHERE id = ?', [$business, $userId]);
                AuditService::log('user.business_changed', 'users', $userId, ['business_id' => $user['business_id'] ?? null], ['business_id' => $business], $db, $actorId);
            }
            $before = ['full_name' => $user['full_name'], 'email' => $user['email']];
            $after = ['full_name' => $fullName, 'email' => $email];
            if ($before !== $after) {
                $db->execute('UPDATE users SET full_name = ?, email = ? WHERE id = ?', [$fullName, $email, $userId]);
                [$b, $a] = AuditService::diff($before, $after);
                AuditService::log('user.updated', 'users', $userId, $b, $a, $db, $actorId);
            }
            if ($role !== $user['role']) {
                $this->changeRole($userId, $role, $actorId);
            }
        });
    }

    /**
     * Gives the user a new one-time password (shown once to the Admin). The
     * user must choose their own at next sign-in; the account is unlocked,
     * every session ends and unused reset links are cancelled.
     *
     * @return string the one-time password
     */
    public function resetPassword(int $userId, int $actorId): string
    {
        $user = $this->find($userId) ?? throw new DomainException('Account not found.');
        if ($userId === $actorId) {
            throw new DomainException('Change your own password under My account.');
        }
        if ((int) $user['is_active'] !== 1) {
            throw new DomainException('This account is deactivated. Activate it before resetting the password.');
        }
        $password = AdminSetupService::generatePassword(16);
        $this->db->transaction(function (Database $db) use ($userId, $password, $actorId): void {
            $db->execute(
                'UPDATE users SET password_hash = ?, must_change_password = 1, password_changed_at = UTC_TIMESTAMP(),
                        failed_login_count = 0, locked_until = NULL WHERE id = ?',
                [password_hash($password, PASSWORD_DEFAULT), $userId]
            );
            $db->execute('UPDATE password_resets SET expires_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()', [$userId]);
            $signedOut = (new AuthService($db))->revokeAllSessions($userId);
            AuditService::log('password.reset_by_admin', 'users', $userId, null,
                ['must_change_password' => 1, 'sessions_signed_out' => $signedOut], $db, $actorId);
        });
        return $password;
    }

    /** Signs the user out on every device. Returns how many sessions ended. */
    public function signOutEverywhere(int $userId, int $actorId): int
    {
        $this->find($userId) ?? throw new DomainException('Account not found.');
        if ($userId === $actorId) {
            throw new DomainException('Use "Sign out other devices" under My account for your own sessions.');
        }
        return $this->db->transaction(function (Database $db) use ($userId, $actorId): int {
            $n = (new AuthService($db))->revokeAllSessions($userId);
            AuditService::log('user.sessions_revoked', 'users', $userId, null, ['sessions_signed_out' => $n], $db, $actorId);
            return $n;
        });
    }

    /**
     * "Forgot password" requests from the last 14 days that matched an active
     * account and have not been followed by a reset.
     *
     * @return list<array<string, mixed>>
     */
    public function openResetRequests(): array
    {
        return $this->db->fetchAll(
            "SELECT a.entity_id AS user_id, MAX(a.created_at) AS requested_at, COUNT(*) AS times, u.username, u.full_name
               FROM audit_logs a JOIN users u ON u.id = a.entity_id AND u.is_active = 1
              WHERE a.action = 'password_reset.requested' AND a.entity_type = 'users'
                AND a.created_at >= UTC_TIMESTAMP() - INTERVAL 14 DAY
                AND NOT EXISTS (
                    SELECT 1 FROM audit_logs b
                     WHERE b.entity_type = 'users' AND b.entity_id = a.entity_id
                       AND b.action IN ('password_reset.issued', 'password.reset', 'password.reset_by_admin', 'password.changed')
                       AND b.created_at >= a.created_at)
              GROUP BY a.entity_id, u.username, u.full_name
              ORDER BY requested_at DESC"
        );
    }
}
