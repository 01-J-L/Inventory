<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Password rules (in line with NIST SP 800-63B: length and a blocklist
 * matter more than forced symbol mixes):
 *
 *  - at least security.password_min_length characters (default 10);
 *  - at most 72 bytes (bcrypt ignores anything after 72 bytes);
 *  - must contain at least one letter and one digit;
 *  - must not contain the username or the email's local part;
 *  - must not be a commonly used password;
 *  - must not repeat one character for the whole password.
 */
final class PasswordPolicy
{
    public const MAX_BYTES = 72;

    /** Frequent passwords and local variants, compared case-insensitively. */
    private const COMMON = [
        'password', 'password1', 'password12', 'password123', 'password1234', 'passw0rd', 'p@ssw0rd', 'p@ssword1',
        '1234567890', '12345678910', '0123456789', '1q2w3e4r5t', 'qwertyuiop', 'qwerty1234', 'qwerty12345',
        'asdfghjkl1', 'zxcvbnm123', 'iloveyou12', 'iloveyou123', 'welcome123', 'welcome1234', 'admin12345',
        'admin123456', 'administrator', 'letmein123', 'changeme123', 'abc1234567', 'abcd123456', 'abcdef1234',
        'trustno1234', 'sunshine123', 'princess123', 'football123', 'baseball123', 'basketball1', 'dragon1234',
        'monkey12345', 'master12345', 'superman123', 'starwars123', 'computer123', 'internet123', 'whatever123',
        'naturganic1', 'naturganic123', 'naturganic2026', 'naturganic2025', 'naturganic12', 'naturganiccorpo1',
        'mahalkita123', 'iloveyou1234', 'pilipinas123', 'philippines1', 'philippines123', 'manila12345',
        'pogi123456', 'ganda12345', 'tagalog1234', 'jesus12345', 'jesuschrist1', 'godisgood123',
        'summer2026', 'winter2026', 'spring2026', 'november2026', 'december2026', 'january2026',
    ];

    /**
     * @return list<string> problems found; empty means the password is acceptable
     */
    public static function check(string $password, string $username = '', string $email = ''): array
    {
        $errors = [];
        $min = max(8, SettingsService::int('security.password_min_length', 10));
        $lower = mb_strtolower($password);

        if (mb_strlen($password) < $min) {
            $errors[] = "Use at least {$min} characters.";
        }
        if (strlen($password) > self::MAX_BYTES) {
            $errors[] = 'Use at most ' . self::MAX_BYTES . ' bytes (about 72 plain characters).';
        }
        if (!preg_match('/\pL/u', $password) || !preg_match('/\d/', $password)) {
            $errors[] = 'Include at least one letter and one number.';
        }
        if (preg_match('/^(.)\1*$/su', $password)) {
            $errors[] = 'Do not repeat a single character.';
        }
        $username = mb_strtolower(trim($username));
        if ($username !== '' && mb_strlen($username) >= 3 && str_contains($lower, $username)) {
            $errors[] = 'Do not include your username.';
        }
        $local = mb_strtolower((string) strstr($email, '@', true));
        if ($local !== '' && mb_strlen($local) >= 3 && str_contains($lower, $local)) {
            $errors[] = 'Do not include your email name.';
        }
        if (in_array($lower, self::COMMON, true)) {
            $errors[] = 'This password is too common. Choose something less predictable.';
        }
        return $errors;
    }
}
