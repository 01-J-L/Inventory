<?php

declare(strict_types=1);

namespace App\Support;

use LogicException;

/**
 * The business (KMB or Naturganic) the current request works in.
 *
 * Set once per request, on the server, by BusinessService::resolve() (from
 * the signed-in user's account and, for Admin/Owner, their session choice)
 * and never from a value the browser sends. Every service that reads or
 * writes business-owned records takes the id from here.
 *
 * Reading it before it is set throws instead of falling back to a default:
 * a query that silently ran against "business 1" would mix the businesses.
 */
final class BusinessContext
{
    /** @var array<string, mixed>|null */
    private static ?array $business = null;

    /** @param array<string, mixed> $business row from the businesses table */
    public static function set(array $business): void
    {
        if (!isset($business['id'], $business['code'], $business['name'])) {
            throw new LogicException('BusinessContext::set() needs a businesses row (id, code, name).');
        }
        $business['id'] = (int) $business['id'];
        self::$business = $business;
    }

    public static function isSet(): bool
    {
        return self::$business !== null;
    }

    /** The active business id. Throws when no business is selected. */
    public static function id(): int
    {
        return (int) self::current()['id'];
    }

    /** @return array<string, mixed> the active businesses row. Throws when none is selected. */
    public static function current(): array
    {
        if (self::$business === null) {
            throw new LogicException('No business is selected for this request.');
        }
        return self::$business;
    }

    public static function name(): string
    {
        return (string) self::current()['name'];
    }

    /** "KMB-" for KMB documents, "" for Naturganic (its numbering is unchanged). */
    public static function numberPrefix(): string
    {
        $p = (string) (self::current()['number_prefix'] ?? '');
        return $p === '' ? '' : $p . '-';
    }

    public static function clear(): void
    {
        self::$business = null;
    }
}
