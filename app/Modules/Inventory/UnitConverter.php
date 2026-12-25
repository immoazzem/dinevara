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
            $total = $quantityMilli * $packSizeMilli;
            if ($total % 1000 !== 0) {
                throw ValidationException::withMessages(['quantity' => 'Pack quantity does not convert exactly.']);
            }

            return intdiv($total, 1000);
        }

        $entry = self::FACTORS[$displayUnit] ?? null;
        if ($entry === null || $entry[0] !== $canonicalUnit) {
            throw ValidationException::withMessages(['quantity' => "Unit {$displayUnit} cannot convert to {$canonicalUnit}."]);
        }

        return $quantityMilli * $entry[1];
    }
}
