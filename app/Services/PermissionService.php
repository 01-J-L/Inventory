<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;

/**
 * Answers "may this role do X?" from the role_permissions table.
 *
 * The signed-in user's role is read from the database on every request
 * (AuthService joins users -> roles), never from the session or the request,
 * so changing someone's role or the matrix takes effect on their next click.
 * Results are cached for the rest of the current request only.
 */
final class PermissionService
{
    /** @var array<int, list<string>> role id => permission codes */
    private static array $cache = [];

    private static ?Database $db = null;

    public static function useDatabase(?Database $db): void
    {
        self::$db = $db;
        self::$cache = [];
    }

    public static function clearCache(): void
    {
        self::$cache = [];
    }

    /** @return list<string> */
    public static function forRole(int $roleId): array
    {
        if (!isset(self::$cache[$roleId])) {
            self::$cache[$roleId] = array_column((self::$db ?? Database::instance())->fetchAll(
                'SELECT p.code FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                  WHERE rp.role_id = ? ORDER BY p.code',
                [$roleId]
            ), 'code');
        }
        return self::$cache[$roleId];
    }

    public const NONE = 'none';
    public const READ = 'read';
    public const FULL = 'full';

    /**
     * Access level to one of the brief's eight modules for a set of codes.
     *
     * @param list<string> $codes
     */
    public static function moduleLevel(string $module, array $codes): string
    {
        $def = Config::get('permissions.modules.' . $module);
        if (!is_array($def)) {
            throw new \InvalidArgumentException("Unknown module: {$module}");
        }
        $hasAll = static fn (array $need): bool => array_diff($need, $codes) === [];
        if (!$hasAll($def['read'])) {
            return self::NONE;
        }
        return $hasAll($def['manage']) ? self::FULL : self::READ;
    }

    /**
     * Every module with its label and level, for the "Your access" panel and navigation.
     *
     * @param list<string> $codes
     * @return array<string, array{label: string, level: string}>
     */
    public static function moduleLevels(array $codes): array
    {
        $out = [];
        foreach ((array) Config::get('permissions.modules', []) as $key => $def) {
            $out[$key] = ['label' => $def['label'], 'level' => self::moduleLevel($key, $codes)];
        }
        return $out;
    }
}
