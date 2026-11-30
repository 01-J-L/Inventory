<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * Reads system_settings (edited by Admin in Phase 12), typed and cached for
 * the current request. If the table or a key is missing, the given default
 * is used, so security limits always have a safe value.
 */
final class SettingsService
{
    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    private static ?Database $db = null;

    public static function useDatabase(?Database $db): void
    {
        self::$db = $db;
        self::$cache = null;
    }

    public static function clearCache(): void
    {
        self::$cache = null;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$cache === null) {
            self::$cache = self::load();
        }
        return array_key_exists($key, self::$cache) ? self::$cache[$key] : $default;
    }

    public static function int(string $key, int $default): int
    {
        $v = self::get($key, $default);
        return is_numeric($v) ? (int) $v : $default;
    }

    public static function bool(string $key, bool $default): bool
    {
        $v = self::get($key, $default);
        return is_bool($v) ? $v : $default;
    }

    /** @return array<string, mixed> */
    private static function load(): array
    {
        try {
            $rows = (self::$db ?? Database::instance())->fetchAll('SELECT setting_key, setting_value, value_type FROM system_settings');
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $value = $r['setting_value'];
            $out[$r['setting_key']] = match ($r['value_type']) {
                'int' => is_numeric($value) ? (int) $value : null,
                'decimal' => is_numeric($value) ? (string) $value : null,
                'bool' => in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true),
                'json' => json_decode((string) $value, true),
                default => $value,
            };
        }
        return $out;
    }

    /**
     * Saves one setting (already validated by the caller) and records the
     * change, old and new value, in the audit trail. Returns false when the
     * value did not change.
     */
    public static function set(string $key, string $value, int $actorId): bool
    {
        $db = self::$db ?? Database::instance();
        $changed = $db->transaction(static function (Database $db) use ($key, $value, $actorId): bool {
            $row = $db->fetch('SELECT setting_value FROM system_settings WHERE setting_key = ? FOR UPDATE', [$key])
                ?? throw new \DomainException("Unknown setting: {$key}");
            if ((string) $row['setting_value'] === $value) {
                return false;
            }
            $db->execute('UPDATE system_settings SET setting_value = ?, updated_by = ? WHERE setting_key = ?', [$value, $actorId > 0 ? $actorId : null, $key]);
            // entity_id is numeric, so the setting's key goes in the change details: "company.phone: old → new".
            AuditService::log('setting.changed', 'system_settings', null, [$key => $row['setting_value']], [$key => $value], $db, $actorId);
            return true;
        });
        self::$cache = null;
        return $changed;
    }

    /**
     * Raw stored values with who changed them last, for the Settings page.
     *
     * @return array<string, array{value: string, updated_at: ?string, updated_by: ?string}>
     */
    public static function stored(): array
    {
        $rows = (self::$db ?? Database::instance())->fetchAll(
            'SELECT s.setting_key, s.setting_value, s.updated_at, u.full_name
               FROM system_settings s LEFT JOIN users u ON u.id = s.updated_by'
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r['setting_key']] = ['value' => (string) $r['setting_value'], 'updated_at' => $r['updated_at'], 'updated_by' => $r['full_name']];
        }
        return $out;
    }

    /**
     * Validates and saves the editable settings of one group, all or nothing.
     * Each changed value is audited by set(). Returns the keys that changed.
     *
     * @param array<string, mixed> $input submitted form (field names from SettingsCatalog::field())
     * @return list<string>
     */
    public static function saveGroup(string $group, array $input, int $actorId): array
    {
        if (!isset(\App\Support\SettingsCatalog::GROUPS[$group])) {
            throw new \DomainException('Unknown settings group.');
        }
        $values = [];
        $errors = [];
        foreach (\App\Support\SettingsCatalog::all() as $key => $def) {
            if ($def['group'] !== $group || $def['kind'] === 'fixed') {
                continue;
            }
            $field = \App\Support\SettingsCatalog::field($key);
            [$value, $error] = \App\Support\SettingsCatalog::clean($def, $input[$field] ?? null);
            if ($error !== null) {
                $errors[$field] = [$error];
            } else {
                $values[$key] = (string) $value;
            }
        }
        if ($errors !== []) {
            $old = $input;
            unset($old['_token'], $old['_method']);
            throw new \App\Exceptions\ValidationException($errors, $old);
        }
        $db = self::$db ?? Database::instance();
        $changed = $db->transaction(static function () use ($values, $actorId): array {
            $changed = [];
            foreach ($values as $key => $value) {
                if (self::set($key, $value, $actorId)) {
                    $changed[] = $key;
                }
            }
            return $changed;
        });
        self::$cache = null;
        return $changed;
    }
}
