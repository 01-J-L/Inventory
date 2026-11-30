<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use RuntimeException;

/**
 * Password reset with one-time links.
 *
 * Q17 default: no email server yet, so an Admin issues the link
 * (php bin/user.php reset-link <username>, and a button in Phase 12) and hands
 * it to the user. "Forgot password" requests are recorded for the Admin.
 *
 *  - the link carries 32 random bytes; only their SHA-256 is stored;
 *  - issuing a new link cancels older unused ones;
 *  - a link works once, and expires (self-service: security.reset_link_minutes,
 *    Admin-issued: security.admin_reset_link_hours);
 *  - a successful reset unlocks the account and signs out every session.
 */
final class PasswordResetService
{
    /** @var callable(): int */
    private $clock;

    public function __construct(private Database $db, ?callable $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    /** @return string the raw token to put in the link (never stored) */
    public function issue(int $userId, ?int $issuedBy = null, ?string $ip = null): string
    {
        $user = $this->db->fetch('SELECT id, is_active FROM users WHERE id = ?', [$userId]);
        if ($user === null) {
            throw new RuntimeException('Account not found.');
        }
        if ((int) $user['is_active'] !== 1) {
            throw new RuntimeException('This account is deactivated. Activate it before issuing a reset link.');
        }

        $minutes = $issuedBy === null
            ? max(5, SettingsService::int('security.reset_link_minutes', 30))
            : max(1, SettingsService::int('security.admin_reset_link_hours', 24)) * 60;

        $token = bin2hex(random_bytes(32));
        $now = $this->now();

        $this->db->transaction(function (Database $db) use ($userId, $issuedBy, $ip, $token, $now, $minutes): void {
            // Cancel any older link that has not been used yet.
            $db->execute(
                'UPDATE password_resets SET expires_at = ? WHERE user_id = ? AND used_at IS NULL AND expires_at > ?',
                [gmdate('Y-m-d H:i:s', $now), $userId, gmdate('Y-m-d H:i:s', $now)]
            );
            $db->insert('password_resets', [
                'user_id' => $userId,
                'token_hash' => hash('sha256', $token),
                'requested_ip' => $ip,
                'issued_by' => $issuedBy,
                'expires_at' => gmdate('Y-m-d H:i:s', $now + $minutes * 60),
                'created_at' => gmdate('Y-m-d H:i:s', $now),
            ]);
            AuditService::log('password_reset.issued', 'users', $userId, null,
                ['valid_minutes' => $minutes], $db, $issuedBy ?? 0);
        });

        return $token;
    }

    /**
     * The reset row and its user if the token is usable now, else null.
     *
     * @return array<string, mixed>|null
     */
    public function findValid(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $row = $this->db->fetch(
            'SELECT pr.id AS reset_id, pr.expires_at, pr.used_at, u.id AS user_id, u.username, u.email, u.full_name, u.is_active
               FROM password_resets pr JOIN users u ON u.id = pr.user_id
              WHERE pr.token_hash = ?',
            [hash('sha256', $token)]
        );
        if ($row === null || $row['used_at'] !== null || (int) $row['is_active'] !== 1) {
            return null;
        }
        if (strtotime($row['expires_at'] . ' UTC') <= $this->now()) {
            return null;
        }
        return $row;
    }

    /**
     * @return list<string> errors; empty on success
     */
    public function reset(string $token, string $new, string $confirm): array
    {
        $valid = $this->findValid($token);
        if ($valid === null) {
            return ['This reset link is invalid, already used, or expired. Ask your Administrator for a new one.'];
        }
        if ($new !== $confirm) {
            return ['The new passwords do not match.'];
        }
        $errors = PasswordPolicy::check($new, (string) $valid['username'], (string) $valid['email']);
        if ($errors !== []) {
            return $errors;
        }

        $now = gmdate('Y-m-d H:i:s', $this->now());
        return $this->db->transaction(function (Database $db) use ($valid, $new, $now): array {
            // Lock the token row so two simultaneous submissions cannot both use it.
            $used = $db->fetchValue('SELECT used_at FROM password_resets WHERE id = ? FOR UPDATE', [$valid['reset_id']]);
            if ($used !== null) {
                return ['This reset link has already been used.'];
            }
            $db->execute('UPDATE password_resets SET used_at = ? WHERE id = ?', [$now, $valid['reset_id']]);
            $db->execute(
                'UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = ?,
                        failed_login_count = 0, locked_until = NULL
                  WHERE id = ?',
                [password_hash($new, PASSWORD_DEFAULT), $now, $valid['user_id']]
            );
            (new AuthService($db, $this->clock))->revokeAllSessions((int) $valid['user_id']);
            AuditService::log('password.reset', 'users', (int) $valid['user_id'], null,
                ['all_sessions_signed_out' => true], $db, (int) $valid['user_id']);
            return [];
        });
    }

    /**
     * "Forgot password": records the request for the Admin. The caller always
     * shows the same message, whether or not the account exists.
     * Limited to 5 requests per IP address per 15 minutes.
     */
    public function recordRequest(string $identifier, string $ip): void
    {
        $since = gmdate('Y-m-d H:i:s', $this->now() - 15 * 60);
        $recent = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM audit_logs WHERE action = 'password_reset.requested' AND ip_address = ? AND created_at >= ?",
            [$ip, $since]
        );
        if ($recent >= 5) {
            return;
        }
        $id = AuthService::normalizeIdentifier($identifier);
        $user = $id === '' ? null : $this->db->fetch(
            'SELECT id FROM users WHERE (username = ? OR email = ?) AND is_active = 1',
            [$id, $id]
        );
        $this->db->insert('audit_logs', [
            'user_id' => null,
            'action' => 'password_reset.requested',
            'entity_type' => $user === null ? null : 'users',
            'entity_id' => $user['id'] ?? null,
            'after_json' => json_encode(['matched_account' => $user !== null], JSON_THROW_ON_ERROR),
            'ip_address' => mb_substr($ip, 0, 45),
            'created_at' => gmdate('Y-m-d H:i:s', $this->now()),
        ]);
    }
}
