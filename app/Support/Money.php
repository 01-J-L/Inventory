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

    // -----------------------------------------------------------------
    // Unit costs: whole 1/10,000 pesos (DECIMAL(14,4) columns), as integers
    // -----------------------------------------------------------------

    /** "123.4567", 123.4567 or 123 to 1234567 (round half up past the 4th decimal). */
    public static function toUnits4(string|int|float|null $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_int($value)) {
            return $value * 10000;
        }
        if (is_float($value)) {
            // Floats here come from DECIMAL(14,4) strings; 6 places then rounding is exact for them.
            $value = number_format($value, 6, '.', '');
        }
        $v = str_replace(',', '', trim($value));
        if (!preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $v, $m)) {
            throw new InvalidArgumentException("Not an amount: {$value}");
        }
        $frac = str_pad($m[3] ?? '', 5, '0');
        $units = (int) $m[2] * 10000 + (int) substr($frac, 0, 4);
        if ((int) $frac[4] >= 5) {
            $units++;
        }
        return $m[1] === '-' ? -$units : $units;
    }

    public static function fromUnits4(int $units): string
    {
        $sign = $units < 0 ? '-' : '';
        $units = abs($units);
        return $sign . intdiv($units, 10000) . '.' . str_pad((string) ($units % 10000), 4, '0', STR_PAD_LEFT);
    }

    /** Integer division rounded half away from zero (exact; no floats). */
    public static function divRound(int $numerator, int $denominator): int
    {
        if ($denominator === 0) {
            throw new InvalidArgumentException('Division by zero.');
        }
        if ($denominator < 0) {
            $numerator = -$numerator;
            $denominator = -$denominator;
        }
        $q = intdiv(abs($numerator), $denominator);
        if ((abs($numerator) % $denominator) * 2 >= $denominator) {
            $q++;
        }
        return $numerator < 0 ? -$q : $q;
    }

    /** ROUND(qty x unit cost, 2) in centavos, exactly as the database CHECK computes it. */
    public static function lineCostCents(int $qty, int $unitCostUnits4): int
    {
        return self::divRound($qty * $unitCostUnits4, 100);
    }
}
