<?php

namespace App\Modules\Inventory;

use Illuminate\Validation\ValidationException;

/**
 * Exact display-unit to canonical-unit conversion (plan 1.1-1.2).
 * Quantities are integer milli-units of the display unit in,
 * integer milli-units of the canonical unit out. No floats.
 */
class UnitConverter
{
    /** display unit => [canonical unit, factor] */
    private const FACTORS = [
        'g' => ['g', 1],
        'kg' => ['g', 1000],
        'ml' => ['ml', 1],
        'L' => ['ml', 1000],
        'pcs' => ['pcs', 1],
        'dozen' => ['pcs', 12],
    ];

    public static function toCanonicalMilli(string $canonicalUnit, string $displayUnit, int $quantityMilli, ?int $packSizeMilli = null): int
    {
        if ($quantityMilli < 0) {
            throw ValidationException::withMessages(['quantity' => 'Quantity cannot be negative.']);
        }

        if ($displayUnit === 'pack') {
            if ($packSizeMilli === null || $packSizeMilli <= 0) {
                throw ValidationException::withMessages(['quantity' => 'This ingredient has no pack size configured.']);
            }
            // Reduce pack/1000 first so exact results never need
            // an overflowing intermediate product.
            $g = self::gcd($packSizeMilli, 1000);
            $packReduced = intdiv($packSizeMilli, $g);
            $denominator = intdiv(1000, $g);
            if ($quantityMilli % $denominator !== 0) {
                throw ValidationException::withMessages(['quantity' => 'Pack quantity does not convert exactly.']);
            }

            return self::checkedMultiply(intdiv($quantityMilli, $denominator), $packReduced);
        }

        $entry = self::FACTORS[$displayUnit] ?? null;
        if ($entry === null || $entry[0] !== $canonicalUnit) {
            throw ValidationException::withMessages(['quantity' => "Unit {$displayUnit} cannot convert to {$canonicalUnit}."]);
        }

        return self::checkedMultiply($quantityMilli, $entry[1]);
    }

    private static function checkedMultiply(int $a, int $b): int
    {
        if ($a !== 0 && $b > intdiv(PHP_INT_MAX, $a)) {
            throw ValidationException::withMessages(['quantity' => 'Quantity is too large to convert exactly.']);
        }

        return $a * $b;
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }
}
