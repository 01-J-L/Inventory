<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Read-only access to the arrays returned by the files in /config.
 * Keys use dot notation: config('database.host').
 */
final class Config
{
    /** @var array<string, mixed> */
    private static array $items = [];

    public static function loadDirectory(string $dir): void
    {
        self::$items = [];
        foreach (glob(rtrim($dir, '/\\') . '/*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            $data = require $file;
            self::$items[$name] = is_array($data) ? $data : [];
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::$items;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    /** Used by tests and the CLI tools only. */
    public static function set(string $key, mixed $value): void
    {
        $ref = &self::$items;
        foreach (explode('.', $key) as $segment) {
            if (!isset($ref[$segment]) || !is_array($ref[$segment])) {
                $ref[$segment] = [];
            }
            $ref = &$ref[$segment];
        }
        $ref = $value;
    }
}
