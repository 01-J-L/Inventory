<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use DomainException;

/**
 * "Manage permissions" for the Admin, inside guardrails that keep the
 * brief's security rules true whatever is clicked:
 *
 *  - the Admin role always holds every permission (nobody can lock the
 *    system out of its own administration);
 *  - only the Admin role may hold users.manage or settings.manage
 *    ("Only Admin has Full Access");
 *  - Warehouse Staff can never be given a permission that shows money,
 *    cost or profit ("Warehouse Staff must not see financial information");
 *  - every change is audited, and one click restores the brief's matrix.
 *
 * Changes take effect on the affected users' next click (permissions are
 * read from the database on every request).
 */
final class PermissionAdminService
{
    /** Permissions that reveal money, cost or profit. */
    public const FINANCIAL = [
        'sales.view', 'sales.create', 'sales.void',
        'distributors.view', 'distributors.manage', 'distributor_profit.view',
        'finance.view', 'finance.manage',
        'reports.view', 'reports.export', 'audit.view',
    ];

    public const ADMIN_ONLY = ['users.manage', 'settings.manage'];

    public function __construct(private Database $db)
    {
    }

    /**
     * Roles, permissions grouped by module, current grants and the brief's
     * defaults, for the matrix page.
     *
     * @return array{roles: array<string, string>, modules: array<string, list<array{code: string, description: string}>>,
     *               grants: array<string, list<string>>, defaults: array<string, list<string>>}
     */
    public function matrix(): array
    {
        $roles = array_column($this->db->fetchAll('SELECT code, name FROM roles ORDER BY id'), 'name', 'code');
        $modules = [];
        foreach ($this->db->fetchAll('SELECT code, module, description FROM permissions ORDER BY id') as $p) {
            $modules[$p['module']][] = ['code' => $p['code'], 'description' => $p['description']];
        }
        $grants = array_fill_keys(array_keys($roles), []);
        foreach ($this->db->fetchAll(
            'SELECT r.code AS role, p.code AS perm FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id ORDER BY p.id'
        ) as $g) {
            $grants[$g['role']][] = $g['perm'];
        }
        return ['roles' => $roles, 'modules' => $modules, 'grants' => $grants, 'defaults' => $this->defaults()];
    }

    /** The brief's matrix (config/permissions.php). @return array<string, list<string>> */
    public function defaults(): array
    {
        $all = array_column($this->db->fetchAll('SELECT code FROM permissions ORDER BY id'), 'code');
        $out = [];
        foreach ((array) Config::get('permissions.matrix', []) as $role => $codes) {
            $out[$role] = $codes === '*' ? $all : array_values(array_unique((array) $codes));
        }
        return $out;
    }

    /** Why a permission cannot be given to a role, or null if it can. */
    public static function blockedReason(string $role, string $code): ?string
    {
        if ($role === 'admin') {
            return 'The Admin role always has every permission.';
        }
        if (in_array($code, self::ADMIN_ONLY, true)) {
            return 'Only the Admin may change users and settings.';
        }
        if ($role === 'warehouse' && in_array($code, self::FINANCIAL, true)) {
            return 'Warehouse Staff must not see financial information.';
        }
        return null;
    }

    /**
     * Replaces one role's permissions with the given codes.
     *
     * @param list<string> $codes
     * @return array{granted: list<string>, revoked: list<string>}
     */
    public function setRole(string $role, array $codes, int $actorId): array
    {
        $roleId = $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]) ?? throw new DomainException('Unknown role.');
        if ($role === 'admin') {
            throw new DomainException('The Admin role always has every permission and cannot be changed.');
        }
        $known = array_column($this->db->fetchAll('SELECT id, code FROM permissions'), 'id', 'code');
        $codes = array_values(array_unique(array_map('strval', $codes)));
        foreach ($codes as $c) {
            if (!isset($known[$c])) {
                throw new DomainException("Unknown permission: {$c}");
            }
            if (($why = self::blockedReason($role, $c)) !== null) {
                throw new DomainException("{$c}: {$why}");
            }
        }

        $result = $this->db->transaction(function (Database $db) use ($roleId, $role, $codes, $known, $actorId): array {
            // Lock the role's rows so two Admins saving at once cannot interleave.
            $db->fetchAll('SELECT permission_id FROM role_permissions WHERE role_id = ? FOR UPDATE', [(int) $roleId]);
            $current = array_column($db->fetchAll(
                'SELECT p.code FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?', [(int) $roleId]
            ), 'code');
            $granted = array_values(array_diff($codes, $current));
            $revoked = array_values(array_diff($current, $codes));
            foreach ($granted as $c) {
                $db->execute('INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)', [(int) $roleId, (int) $known[$c]]);
            }
            foreach ($revoked as $c) {
                $db->execute('DELETE FROM role_permissions WHERE role_id = ? AND permission_id = ?', [(int) $roleId, (int) $known[$c]]);
            }
            if ($granted !== [] || $revoked !== []) {
                AuditService::log('permissions.changed', 'role_permissions', (int) $roleId,
                    ['role' => $role, 'revoked' => $revoked], ['role' => $role, 'granted' => $granted], $db, $actorId);
            }
            return ['granted' => $granted, 'revoked' => $revoked];
        });
        PermissionService::clearCache();
        return $result;
    }

    /**
     * Puts every role back to the brief's matrix.
     *
     * @return array{granted: list<string>, revoked: list<string>} as "role:permission"
     */
    public function restoreDefaults(int $actorId): array
    {
        $granted = [];
        $revoked = [];
        $this->db->transaction(function () use ($actorId, &$granted, &$revoked): void {
            foreach ($this->defaults() as $role => $codes) {
                if ($role === 'admin') {
                    continue;
                }
                $r = $this->setRole($role, $codes, $actorId);
                foreach ($r['granted'] as $c) {
                    $granted[] = "{$role}:{$c}";
                }
                foreach ($r['revoked'] as $c) {
                    $revoked[] = "{$role}:{$c}";
                }
            }
            // The Admin role is never editable, but make sure it is complete.
            $this->db->execute(
                "INSERT IGNORE INTO role_permissions (role_id, permission_id)
                 SELECT r.id, p.id FROM roles r CROSS JOIN permissions p WHERE r.code = 'admin'"
            );
        });
        PermissionService::clearCache();
        return ['granted' => $granted, 'revoked' => $revoked];
    }

    /**
     * Roles whose grants differ from the brief's matrix.
     *
     * @return array<string, array{extra: list<string>, missing: list<string>}>
     */
    public function differences(): array
    {
        $m = $this->matrix();
        $out = [];
        foreach ($m['defaults'] as $role => $codes) {
            $have = $m['grants'][$role] ?? [];
            $extra = array_values(array_diff($have, $codes));
            $missing = array_values(array_diff($codes, $have));
            if ($extra !== [] || $missing !== []) {
                $out[$role] = ['extra' => $extra, 'missing' => $missing];
            }
        }
        return $out;
    }
}
