<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * The Administrator's dashboard (/admin, Admin role only): accounts, sign-in
 * security, permission and settings changes, and system health. Everything
 * is read live from the database; nothing is cached or estimated.
 */
final class AdminDashboardService
{
    public function __construct(private Database $db)
    {
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        return [
            'users_by_role' => $this->db->fetchAll(
                'SELECT r.code, r.name, COUNT(u.id) AS total, COALESCE(SUM(u.is_active = 1), 0) AS active
                   FROM roles r LEFT JOIN users u ON u.role_id = r.id
                  GROUP BY r.id, r.code, r.name ORDER BY r.id'
            ),
            'locked' => $this->db->fetchAll(
                'SELECT u.id, u.username, u.full_name, u.locked_until, r.name AS role_name
                   FROM users u JOIN roles r ON r.id = u.role_id
                  WHERE u.is_active = 1 AND u.locked_until > UTC_TIMESTAMP() ORDER BY u.locked_until DESC'
            ),
            'must_change' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM users WHERE is_active = 1 AND must_change_password = 1'),
            'active_sessions' => (int) $this->db->fetchValue(
                'SELECT COUNT(*) FROM user_sessions WHERE revoked_at IS NULL AND last_seen_at >= UTC_TIMESTAMP() - INTERVAL 12 HOUR'
            ),
            'failed_24h' => (int) $this->db->fetchValue(
                'SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND attempted_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY'
            ),
            'failed_by_reason' => array_map('intval', array_column($this->db->fetchAll(
                'SELECT failure_reason, COUNT(*) AS n FROM login_attempts
                  WHERE success = 0 AND attempted_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
                  GROUP BY failure_reason ORDER BY n DESC'
            ), 'n', 'failure_reason')),
            'recent_failed' => $this->db->fetchAll(
                'SELECT identifier, ip_address, failure_reason, attempted_at FROM login_attempts
                  WHERE success = 0 ORDER BY id DESC LIMIT 8'
            ),
            'denied_7d' => (int) $this->db->fetchValue(
                "SELECT COUNT(*) FROM audit_logs WHERE action = 'access.denied' AND created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY"
            ),
            'security_changes' => $this->db->fetchAll(
                "SELECT a.id, a.action, a.entity_type, a.entity_id, a.before_json, a.after_json, a.created_at,
                        COALESCE(a.actor_username, u.username) AS username
                   FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
                  WHERE a.action IN ('user.created', 'user.updated', 'user.role_changed', 'user.activated', 'user.deactivated',
                                     'user.unlocked', 'password.reset_by_admin', 'password_reset.issued', 'permissions.changed',
                                     'setting.changed', 'user.sessions_revoked')
                  ORDER BY a.id DESC LIMIT 12"
            ),
            'pending_migrations' => (new MigrationService($this->db))->pending(),
        ];
    }
}
