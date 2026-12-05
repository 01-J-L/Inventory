<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Exact unit-cost arithmetic in 1/10,000 peso ("units"), the precision of
 * the DECIMAL(14,4) average-cost columns. Money (2 decimals) is in Money.
 *
 * Every rounding is half-up, the same as MySQL's ROUND() on DECIMAL, so a
 * value computed here equals what the database CHECK constraints compute.
 * No float ever takes part in a calculation: floats passed in (legacy
 * callers) are first printed to 4 decimals, which is exact for any value
 * that came from a DECIMAL(14,4) column.
 */
final class Cost
{
    public const SCALE = 10000;

    public static function toUnits(string|int|float|null $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_int($value)) {
            return $value * self::SCALE;
        }
        if (is_float($value)) {
            $value = sprintf('%.4F', $value);
        }
        $v = str_replace(',', '', trim($value));
        if (!preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $v, $m)) {
            throw new InvalidArgumentException("Not a cost: {$value}");
        }
        $frac = str_pad($m[3] ?? '', 5, '0');
        $units = (int) $m[2] * self::SCALE + (int) substr($frac, 0, 4);
        if ((int) $frac[4] >= 5) {
            $units++;   // half-up on the 5th decimal
        }
        return $m[1] === '-' ? -$units : $units;
    }

    public static function fromUnits(int $units): string
    {
        $sign = $units < 0 ? '-' : '';
        $units = abs($units);
        return $sign . intdiv($units, self::SCALE) . '.' . str_pad((string) ($units % self::SCALE), 4, '0', STR_PAD_LEFT);
    }

    /** Half-up integer division for non-negative numerators and positive divisors (negatives round away from zero). */
    public static function divRound(int $num, int $den): int
    {
        if ($den <= 0) {
            throw new InvalidArgumentException('Divisor must be positive.');
        }
        $q = intdiv(abs($num) * 2 + $den, 2 * $den);
        return $num < 0 ? -$q : $q;
    }

    /** ROUND(qty × unit_cost, 2) in centavos: the line_cost the CHECK constraints expect. */
    public static function lineCostCents(int $qty, int $costUnits): int
    {
        return self::divRound($qty * $costUnits, 100);
    }

    /** Moving weighted average after $qty units arrive at $costUnits. */
    public static function weightedAverage(int $stock, int $avgUnits, int $qty, int $costUnits): int
    {
        $total = $stock + $qty;
        if ($total <= 0) {
            return $avgUnits;
        }
        return self::divRound($stock * $avgUnits + $qty * $costUnits, $total);
    }

    /** Average after $qty units leave at the cost they came in at (reversal). Never negative. */
    public static function averageAfterRemoval(int $stock, int $avgUnits, int $qty, int $costUnits): int
    {
        $remaining = $stock - $qty;
        if ($remaining <= 0) {
            return $avgUnits;
        }
        return max(0, self::divRound($stock * $avgUnits - $qty * $costUnits, $remaining));
    }

    /**
     * round(a × b ÷ c) without overflowing 64-bit integers for the sizes a
     * POS handles (a, b ≥ 0, c > 0, and the remainder product < 9.2e18,
     * i.e. order amounts up to about ₱30 million). Refuses rather than
     * silently losing precision beyond that.
     */
    public static function mulDivRound(int $a, int $b, int $c): int
    {
        if ($a < 0 || $b < 0 || $c <= 0) {
            throw new InvalidArgumentException('mulDivRound expects a, b >= 0 and c > 0.');
        }
        $q = intdiv($a, $c);
        $r = $a % $c;
        if ($b !== 0 && ($r > intdiv(PHP_INT_MAX, $b) || $q > intdiv(PHP_INT_MAX, max($b, 1)))) {
            throw new InvalidArgumentException('Amount too large to calculate exactly.');
        }
        return $q * $b + self::divRound($r * $b, $c);
    }

    /**
     * Net cost per unit, in units, of a line worth $lineCents after it takes
     * its share of an order-level discount ($discountCents spread over the
     * order $subtotalCents in proportion to each line).
     */
    public static function netUnitCost(int $lineCents, int $qty, int $discountCents, int $subtotalCents): int
    {
        if ($qty <= 0) {
            return 0;
        }
        $lineUnits = $lineCents * 100;
        $share = ($discountCents > 0 && $subtotalCents > 0) ? self::mulDivRound($discountCents * 100, $lineCents, $subtotalCents) : 0;
        return self::divRound(max(0, $lineUnits - $share), $qty);
    }

    /** Units per item from a centavo amount spread over $qty items. */
    public static function perUnitFromCents(int $cents, int $qty): int
    {
        return $qty > 0 ? self::divRound($cents * 100, $qty) : 0;
    }
}
