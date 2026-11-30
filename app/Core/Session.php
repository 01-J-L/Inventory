<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Hardened wrapper around PHP's native session.
 *
 *  - cookie: HttpOnly, SameSite=Lax, Secure when HTTPS is forced, scoped to the app path;
 *  - strict mode: PHP refuses session IDs it did not create (blocks fixation);
 *  - idle timeout: a session unused for SESSION_IDLE_MINUTES is destroyed;
 *  - regenerate(): called after login and privilege changes (Phase 3).
 *
 * Flash data survives exactly one following request.
 */
final class Session
{
    private const FLASH_NEW = '_flash_new';
    private const FLASH_OLD = '_flash_old';
    private const LAST_ACTIVITY = '_last_activity';

    private static bool $expiredThisRequest = false;

    public static function start(string $cookiePath = '/'): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (PHP_SAPI === 'cli') {
            // CLI scripts and tests use an in-memory array instead of a cookie session.
            $_SESSION ??= [];
            return;
        }

        $secure = (bool) Config::get('session.secure', false);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.gc_maxlifetime', (string) (self::idleSeconds() + 300));

        $savePath = (string) Config::get('session.save_path', '');
        if ($savePath !== '') {
            if (!is_dir($savePath)) {
                @mkdir($savePath, 0770, true);
            }
            session_save_path($savePath);
        }

        session_name((string) Config::get('session.name', 'ngc_session'));
        session_set_cookie_params([
            'lifetime' => 0,                      // browser-session cookie
            'path' => $cookiePath === '' ? '/' : rtrim($cookiePath, '/') . '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
        self::enforceIdleTimeout();
        self::ageFlash();
    }

    private static function idleSeconds(): int
    {
        return max(1, (int) Config::get('session.idle_minutes', 30)) * 60;
    }

    private static function enforceIdleTimeout(): void
    {
        $now = time();
        $last = $_SESSION[self::LAST_ACTIVITY] ?? null;
        if (is_int($last) && ($now - $last) > self::idleSeconds()) {
            $_SESSION = [];
            session_regenerate_id(true);
            self::$expiredThisRequest = true;
        }
        $_SESSION[self::LAST_ACTIVITY] = $now;
    }

    /** True when this request found an idle session and cleared it. */
    public static function expiredThisRequest(): bool
    {
        return self::$expiredThisRequest;
    }

    private static function ageFlash(): void
    {
        $_SESSION[self::FLASH_OLD] = $_SESSION[self::FLASH_NEW] ?? [];
        $_SESSION[self::FLASH_NEW] = [];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function has(string $key): bool
    {
        return isset($_SESSION[$key]);
    }

    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /** Stores a value for the next request only. */
    public static function flash(string $key, mixed $value): void
    {
        $_SESSION[self::FLASH_NEW][$key] = $value;
    }

    public static function getFlash(string $key, mixed $default = null): mixed
    {
        return $_SESSION[self::FLASH_OLD][$key] ?? $_SESSION[self::FLASH_NEW][$key] ?? $default;
    }

    /**
     * New session ID, same data. Must be called after login and after any
     * role change to defeat session fixation.
     */
    public static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            return;
        }
        if (PHP_SAPI === 'cli') {
            $_SESSION['_cli_session_id'] = bin2hex(random_bytes(24));
        }
    }

    /**
     * The current session ID. On the command line (tests, scripts) a random
     * stand-in ID is kept in the array session so the same code paths run.
     */
    public static function id(): string
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return session_id();
        }
        $_SESSION ??= [];
        if (!isset($_SESSION['_cli_session_id'])) {
            $_SESSION['_cli_session_id'] = bin2hex(random_bytes(24));
        }
        return (string) $_SESSION['_cli_session_id'];
    }

    /** Ends the session completely (logout). */
    public static function destroy(): void
    {
        $_SESSION = [];
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $p['path'],
            'domain' => $p['domain'],
            'secure' => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?: 'Lax',
        ]);
        session_destroy();
    }
}
