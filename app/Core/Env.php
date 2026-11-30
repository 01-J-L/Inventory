<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Minimal, dependency-free .env loader.
 *
 * Supported syntax:
 *   KEY=value
 *   KEY="value with spaces and \"escapes\""
 *   KEY='literal value'
 *   # full-line comments and   KEY=value # trailing comments (unquoted values only)
 *   export KEY=value
 *
 * Real environment variables (set by Apache, the OS, or CI) always win over
 * values from the file, so production servers can inject secrets without a file.
 */
final class Env
{
    /** @var array<string, string> */
    private static array $values = [];

    private static bool $loaded = false;

    public static function load(string $file): void
    {
        self::$values = [];
        self::$loaded = true;

        if (!is_file($file)) {
            return; // Allowed: production may provide real environment variables instead.
        }
        if (!is_readable($file)) {
            throw new RuntimeException("The environment file exists but is not readable: {$file}");
        }

        self::$values = self::parse((string) file_get_contents($file));
    }

    /**
     * @return array<string, string>
     */
    public static function parse(string $contents): array
    {
        $values = [];
        $contents = str_replace(["\r\n", "\r"], "\n", $contents);
        // Strip a UTF-8 BOM that Windows editors sometimes add.
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        foreach (explode("\n", $contents) as $lineNo => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }

            $eq = strpos($line, '=');
            if ($eq === false) {
                throw new RuntimeException('Invalid .env line ' . ($lineNo + 1) . ': missing "=".');
            }

            $key = trim(substr($line, 0, $eq));
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                throw new RuntimeException('Invalid .env key on line ' . ($lineNo + 1) . ": {$key}");
            }

            $values[$key] = self::parseValue(trim(substr($line, $eq + 1)));
        }

        return $values;
    }

    private static function parseValue(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        $quote = $raw[0];
        if ($quote === '"' || $quote === "'") {
            $end = strrpos($raw, $quote);
            if ($end === 0) {
                throw new RuntimeException('Unterminated quoted value in .env: ' . $raw);
            }
            $inner = substr($raw, 1, $end - 1);
            if ($quote === '"') {
                $inner = strtr($inner, ['\\n' => "\n", '\\"' => '"', '\\\\' => '\\']);
            }
            return $inner;
        }

        // Unquoted: a value that starts with "#" is empty ("KEY=   # note"),
        // otherwise drop a trailing " # comment".
        if ($raw[0] === '#') {
            return '';
        }
        $hash = strpos($raw, ' #');
        if ($hash !== false) {
            $raw = substr($raw, 0, $hash);
        }
        return trim($raw);
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = getenv($key);
        if ($value === false) {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        }
        if ($value === null || (is_array($value))) {
            $value = self::$values[$key] ?? null;
        }
        if ($value === null) {
            return $default;
        }

        return self::cast((string) $value);
    }

    public static function has(string $key): bool
    {
        return getenv($key) !== false || array_key_exists($key, self::$values);
    }

    public static function isLoaded(): bool
    {
        return self::$loaded;
    }

    private static function cast(string $value): mixed
    {
        return match (strtolower($value)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'null', '(null)' => null,
            'empty', '(empty)' => '',
            default => $value,
        };
    }
}
