<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * Reads system_settings (edited by Admin in Phase 12), typed and cached for
 * the current request. If the table or a key is missing, the given default
 * is used, so security limits always have a safe value.
 *
 * MAIN / KMB (migration 0012): settings in the groups company, receipt,
 * inventory and sales belong to a business. A business's own value (table
 * business_settings) overrides the shared default in system_settings, so
 * KMB has its own name, address, TIN, receipt text and document prefixes.
 * Security settings stay shared.
 */
final class SettingsService
{
    /** Groups whose values belong to one business. */
    public const BUSINESS_GROUPS = ['company', 'receipt', 'inventory', 'sales'];

    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    /** Business the cache was built for. */
    private static int|null|false $cacheBusiness = false;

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
        if (self::$cache === null || self::$cacheBusiness !== \App\Core\Business::id()) {
            self::$cacheBusiness = \App\Core\Business::id();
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
            $rows = (self::$db ?? Database::instance())->fetchAll('SELECT setting_key, setting_value, value_type, setting_group FROM system_settings');
        } catch (Throwable) {
            return [];
        }
        $own = self::businessValues();
        foreach ($rows as &$r) {
            if (in_array($r['setting_group'], self::BUSINESS_GROUPS, true) && array_key_exists($r['setting_key'], $own)) {
                $r['setting_value'] = $own[$r['setting_key']]['value'];
            }
        }
        unset($r);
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
     * The active business's own values (business_settings), or none before
     * migration 0012 / in unscoped mode.
     *
     * @return array<string, array{value: ?string, updated_at: ?string, updated_by: ?string}>
     */
    private static function businessValues(): array
    {
        $business = \App\Core\Business::id();
        if ($business === null) {
            return [];
        }
        try {
            $rows = (self::$db ?? Database::instance())->fetchAll(
                'SELECT b.setting_key, b.setting_value, b.updated_at, u.full_name
                   FROM business_settings b LEFT JOIN users u ON u.id = b.updated_by WHERE b.business_id = ?',
                [$business]
            );
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[$r['setting_key']] = ['value' => $r['setting_value'], 'updated_at' => $r['updated_at'], 'updated_by' => $r['full_name']];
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
            $row = $db->fetch('SELECT setting_value, setting_group FROM system_settings WHERE setting_key = ? FOR UPDATE', [$key])
                ?? throw new \DomainException("Unknown setting: {$key}");
            $business = \App\Core\Business::id();
            if ($business !== null && in_array($row['setting_group'], self::BUSINESS_GROUPS, true)) {
                // This business's own value; the other business is not affected.
                $own = $db->fetch('SELECT setting_value FROM business_settings WHERE business_id = ? AND setting_key = ? FOR UPDATE', [$business, $key]);
                $old = $own !== null ? (string) $own['setting_value'] : (string) $row['setting_value'];
                if ($old === $value) {
                    return false;
                }
                $db->execute(
                    'INSERT INTO business_settings (business_id, setting_key, setting_value, updated_by) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)',
                    [$business, $key, $value, $actorId > 0 ? $actorId : null]
                );
                AuditService::log('setting.changed', 'business_settings', $business, [$key => $old], [$key => $value], $db, $actorId);
                return true;
            }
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
        $groups = [];
        try {
            $groups = array_column((self::$db ?? Database::instance())->fetchAll('SELECT setting_key, setting_group FROM system_settings'), 'setting_group', 'setting_key');
        } catch (Throwable) {
        }
        $own = self::businessValues();
        $out = [];
        foreach ($rows as $r) {
            $k = $r['setting_key'];
            $out[$k] = in_array($groups[$k] ?? '', self::BUSINESS_GROUPS, true) && isset($own[$k])
                ? ['value' => (string) $own[$k]['value'], 'updated_at' => $own[$k]['updated_at'], 'updated_by' => $own[$k]['updated_by']]
                : ['value' => (string) $r['setting_value'], 'updated_at' => $r['updated_at'], 'updated_by' => $r['full_name']];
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
