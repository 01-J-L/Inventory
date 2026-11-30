<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Writes the append-only audit trail (audit_logs). The database refuses
 * updates and deletes on that table, so entries are permanent.
 *
 *   AuditService::log('user.deactivated', 'users', 12, ['is_active' => 1], ['is_active' => 0]);
 *
 * Secrets are never logged: keys such as password and token are masked.
 */
final class AuditService
{
    private const MASK = ['password', 'password_hash', 'token', 'token_hash', '_token', 'secret'];

    private static ?Database $defaultDb = null;

    private static ?int $actorOverride = null;

    private static bool $actorOverridden = false;

    private static ?string $ip = null;

    private static ?string $userAgent = null;

    /** Points audit writes at another connection (tests); null = the app database. */
    public static function useDatabase(?Database $db): void
    {
        self::$defaultDb = $db;
    }

    /** Set once per web request by the App (ip / user agent of the caller). */
    public static function setRequestContext(?string $ip, ?string $userAgent): void
    {
        self::$ip = $ip;
        self::$userAgent = $userAgent !== null ? mb_substr($userAgent, 0, 255) : null;
    }

    /** Lets CLI scripts and services name the acting user explicitly (null = system). */
    public static function actingAs(?int $userId): void
    {
        self::$actorOverride = $userId;
        self::$actorOverridden = true;
    }

    public static function resetActor(): void
    {
        self::$actorOverride = null;
        self::$actorOverridden = false;
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public static function log(
        string $action,
        ?string $entityType = null,
        int|string|null $entityId = null,
        ?array $before = null,
        ?array $after = null,
        ?Database $db = null,
        ?int $actorId = null,
    ): int {
        // $actorId: a user id, 0 for "the system" (no user), or null = the signed-in user.
        $actor = match (true) {
            $actorId === 0 => null,
            $actorId !== null => $actorId,
            self::$actorOverridden => self::$actorOverride,
            default => \App\Core\Auth::id(),
        };

        return ($db ?? self::$defaultDb ?? Database::instance())->insert('audit_logs', [
            'user_id' => $actor,
            'action' => mb_substr($action, 0, 60),
            'entity_type' => $entityType,
            'entity_id' => $entityId === null ? null : (int) $entityId,
            'before_json' => $before === null ? null : self::json(self::mask($before)),
            'after_json' => $after === null ? null : self::json(self::mask($after)),
            'ip_address' => self::$ip,
            'user_agent' => self::$userAgent,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Only the fields that differ, for compact before/after records.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function diff(array $before, array $after): array
    {
        $b = [];
        $a = [];
        foreach ($after as $key => $value) {
            $old = $before[$key] ?? null;
            if ((string) $old !== (string) $value) {
                $b[$key] = $old;
                $a[$key] = $value;
            }
        }
        return [$b, $a];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private static function mask(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::MASK, true)) {
                $data[$k] = '***';
            } elseif (is_array($v)) {
                $data[$k] = self::mask($v);
            }
        }
        return $data;
    }

    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
