<?php

namespace App\Support;

/**
 * Bangladeshi mobile numbers: accepts 01XXXXXXXXX, 8801XXXXXXXXX
 * or +8801XXXXXXXXX and normalizes to +8801XXXXXXXXX.
 */
class BdPhone
{
    public static function normalize(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (preg_match('/^01[3-9]\d{8}$/', $digits)) {
            return '+880'.substr($digits, 1);
        }
        if (preg_match('/^8801[3-9]\d{8}$/', $digits)) {
            return '+'.$digits;
        }

        return null;
    }

    public static function isValid(string $phone): bool
    {
        return self::normalize($phone) !== null;
    }
}
