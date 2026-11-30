<?php

declare(strict_types=1);

namespace App\Core;

use App\Services\AuthService;

/**
 * The signed-in user for the current request.
 *
 *   Auth::check()  true when someone is signed in
 *   Auth::user()   their row (no password hash) + role_code, role_name
 *   Auth::id()     their id or null
 *
 * The session is validated once per request (see AuthService::resolveSessionUser)
 * and the result is cached until the request ends.
 */
final class Auth
{
    private static ?AuthService $service = null;

    /** @var array<string, mixed>|null */
    private static ?array $user = null;

    private static bool $resolved = false;

    private static ?string $failure = null;

    public static function service(): AuthService
    {
        return self::$service ??= new AuthService(Database::instance());
    }

    /** Swap the service (tests). Also clears the cached user. */
    public static function useService(?AuthService $service): void
    {
        self::$service = $service;
        self::forget();
    }

    /** @return array<string, mixed>|null */
    public static function user(): ?array
    {
        if (!self::$resolved) {
            self::$resolved = true;
            if (PHP_SAPI === 'cli' && self::$service === null && !isset($_SESSION['auth'])) {
                return null; // CLI scripts have no signed-in user
            }
            self::$user = self::service()->resolveSessionUser();
            self::$failure = self::$user === null ? self::service()->lastFailure() : null;
        }
        return self::$user;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u === null ? null : (int) $u['id'];
    }

    /** @return list<string> permission codes of the signed-in user's role (empty when signed out) */
    public static function permissions(): array
    {
        $user = self::user();
        return $user === null ? [] : \App\Services\PermissionService::forRole((int) $user['role_id']);
    }

    /** True when the signed-in user's role holds the permission code. */
    public static function can(string $permission): bool
    {
        return in_array($permission, self::permissions(), true);
    }

    /** revoked | inactive | expired | null, explaining why the session ended. */
    public static function failure(): ?string
    {
        self::user();
        return self::$failure;
    }

    /** Clears the per-request cache (after login, logout or password change). */
    public static function forget(): void
    {
        \App\Services\PermissionService::clearCache();
        self::$user = null;
        self::$resolved = false;
        self::$failure = null;
    }
}
