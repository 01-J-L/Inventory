<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Daily log files in storage/logs (outside the web root), one JSON context
 * per line. Secrets in the context are masked before they are written.
 *
 * This is the technical log for developers. Business events (who changed a
 * price, who voided a sale) go to the audit_logs table from Phase 11.
 */
final class Logger
{
    private const LEVELS = ['debug' => 100, 'info' => 200, 'warning' => 300, 'error' => 400, 'critical' => 500];

    private const SECRET_KEYS = ['password', 'pass', 'pwd', 'token', '_token', 'secret', 'app_key', 'authorization', 'cookie', 'db_password'];

    public static function debug(string $message, array $context = []): void
    {
        self::log('debug', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::log('info', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::log('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::log('error', $message, $context);
    }

    public static function critical(string $message, array $context = []): void
    {
        self::log('critical', $message, $context);
    }

    public static function log(string $level, string $message, array $context = []): void
    {
        $min = self::LEVELS[strtolower((string) Config::get('app.log_level', 'debug'))] ?? 100;
        if ((self::LEVELS[$level] ?? 100) < $min) {
            return;
        }

        $dir = storage_path('logs');
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            error_log("[naturganic] cannot create log directory {$dir}: {$message}");
            return;
        }

        // File name follows the business day in Manila; the line itself carries UTC.
        $tz = new DateTimeZone((string) Config::get('app.timezone', 'Asia/Manila'));
        $now = new DateTimeImmutable('now', $tz);
        $file = $dir . '/app-' . $now->format('Y-m-d') . '.log';

        $line = sprintf(
            "[%s] %s: %s%s\n",
            gmdate('Y-m-d\TH:i:s\Z'),
            strtoupper($level),
            self::oneLine($message),
            $context === [] ? '' : ' ' . self::encode(self::mask($context))
        );

        if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === false) {
            error_log("[naturganic] cannot write log file {$file}: {$message}");
        }
    }

    /** @return array<string, mixed> */
    public static function exceptionContext(Throwable $e): array
    {
        return [
            'exception' => get_class($e),
            'message' => $e->getMessage(),
            'file' => $e->getFile() . ':' . $e->getLine(),
            'trace' => array_slice(explode("\n", $e->getTraceAsString()), 0, 15),
        ];
    }

    private static function oneLine(string $s): string
    {
        return str_replace(["\r", "\n"], ['\\r', '\\n'], $s);
    }

    private static function mask(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true)) {
                $context[$key] = '***';
            } elseif (is_array($value)) {
                $context[$key] = self::mask($value);
            }
        }
        return $context;
    }

    private static function encode(array $context): string
    {
        $json = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $json === false ? '{}' : $json;
    }
}
