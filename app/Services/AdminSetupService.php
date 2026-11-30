<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Validator;
use RuntimeException;

/**
 * Creates the first Admin account.
 *
 *  - runs only while no active Admin exists (afterwards, Admins create users in the app);
 *  - by default a cryptographically secure one-time password is generated, shown
 *    once, and the account must change it at first sign-in;
 *  - bin/install.php passes the default "admin" password instead, and the owner
 *    can change it from My account > Change password;
 *  - the password is never stored or logged in plain text;
 *  - the creation is written to the audit trail.
 */
final class AdminSetupService
{
    /** No 0/O, 1/l/I: easy to read off a screen and type once. */
    private const ALPHABET_UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    private const ALPHABET_LOWER = 'abcdefghijkmnopqrstuvwxyz';
    private const ALPHABET_DIGIT = '23456789';
    private const ALPHABET_SYMBOL = '!@#$%*?-_';

    public function __construct(private Database $db)
    {
    }

    public function activeAdminExists(): bool
    {
        return (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id WHERE r.code = 'admin' AND u.is_active = 1"
        ) > 0;
    }

    /**
     * @param string|null $password           null generates a strong random one-time password
     * @param bool        $mustChangePassword force a new password at first sign-in
     *
     * @return array{id: int, username: string, password: string}
     *         the password is returned so the CLI can show it once
     */
    public function createFirstAdmin(
        string $fullName,
        string $username,
        string $email,
        ?string $password = null,
        bool $mustChangePassword = true
    ): array {
        $v = Validator::make(
            ['full_name' => $fullName, 'username' => $username, 'email' => $email],
            [
                'full_name' => 'required|string|min:2|max:120',
                'username' => 'required|alpha_dash|min:3|max:50',
                'email' => 'required|email|max:190',
            ],
            ['full_name' => 'Full name', 'username' => 'Username', 'email' => 'Email']
        );
        if ($v->fails()) {
            $messages = array_merge(...array_values($v->errors()));
            throw new RuntimeException(implode(' ', $messages));
        }
        $data = $v->validated();

        $password = $password !== null && $password !== '' ? $password : self::generatePassword(16);

        $id = $this->db->transaction(function (Database $db) use ($data, $password, $mustChangePassword): int {
            // Checked inside the transaction, with the roles row locked, so two
            // setup runs at the same moment cannot both create an Admin.
            $roleId = $db->fetchValue("SELECT id FROM roles WHERE code = 'admin' FOR UPDATE");
            if ($roleId === null) {
                throw new RuntimeException('Roles are not seeded yet. Run: php bin/seed.php');
            }
            if ($this->activeAdminExists()) {
                throw new RuntimeException('An active Admin already exists. Further accounts are created inside the application.');
            }
            $taken = (int) $db->fetchValue(
                'SELECT COUNT(*) FROM users WHERE username = ? OR email = ?',
                [$data['username'], $data['email']]
            );
            if ($taken > 0) {
                throw new RuntimeException('That username or email is already used by another account.');
            }

            $now = gmdate('Y-m-d H:i:s');
            $userId = $db->insert('users', [
                'role_id' => (int) $roleId,
                'username' => $data['username'],
                'email' => strtolower($data['email']),
                'full_name' => $data['full_name'],
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'is_active' => 1,
                'must_change_password' => $mustChangePassword ? 1 : 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $db->insert('audit_logs', [
                'user_id' => null,
                'action' => 'user.created',
                'entity_type' => 'users',
                'entity_id' => $userId,
                'after_json' => json_encode([
                    'username' => $data['username'],
                    'email' => strtolower($data['email']),
                    'role' => 'admin',
                    'via' => 'bin/install.php (first Admin setup)',
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'ip_address' => null,
                'created_at' => $now,
            ]);

            return $userId;
        });

        return ['id' => $id, 'username' => $data['username'], 'password' => $password];
    }

    /** Random password with at least one upper, lower, digit and symbol. */
    public static function generatePassword(int $length = 16): string
    {
        $sets = [self::ALPHABET_UPPER, self::ALPHABET_LOWER, self::ALPHABET_DIGIT, self::ALPHABET_SYMBOL];
        $all = implode('', $sets);
        $chars = [];
        foreach ($sets as $set) {
            $chars[] = $set[random_int(0, strlen($set) - 1)];
        }
        while (count($chars) < $length) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        // Fisher-Yates shuffle with a CSPRNG (str_shuffle is not cryptographically secure).
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }
        return implode('', $chars);
    }
}
