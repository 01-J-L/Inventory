<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Exact peso arithmetic in whole centavos (integers), so 0.1 + 0.2 never
 * becomes 0.30000000000000004. Amounts enter as strings from forms or the
 * database ("1234.5", "1,234.50") and leave as "1234.50".
 */
final class Money
{
    /** Is this a valid non-negative amount with at most 2 decimals? Commas allowed. */
    public static function isValid(mixed $value): bool
    {
        if (is_int($value)) {
            return $value >= 0;
        }
        if (!is_string($value)) {
            return false;
        }
        $v = str_replace(',', '', trim($value));
        return (bool) preg_match('/^\d{1,12}(\.\d{1,2})?$/', $v);
    }

    public static function toCents(string|int|null $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_int($value)) {
            return $value * 100;
        }
        $v = str_replace(',', '', trim($value));
        if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,4}))?$/', $v, $m)) {
            throw new InvalidArgumentException("Not an amount: {$value}");
        }
        $frac = str_pad($m[3] ?? '', 4, '0');
        $cents = (int) $m[2] * 100 + (int) substr($frac, 0, 2);
        // Round half up on the 3rd/4th decimal (database values may carry 4).
        if ((int) substr($frac, 2, 2) >= 50) {
            $cents++;
        }
        return $m[1] === '-' ? -$cents : $cents;
    }

    public static function fromCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);
        return $sign . intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
