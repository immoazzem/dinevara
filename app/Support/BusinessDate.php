<?php

namespace App\Support;

use App\Modules\Floor\Models\Branch;
use Carbon\CarbonImmutable;

/**
 * Business date for a branch: the calendar date in the branch timezone,
 * shifted back when the local time is before the branch cut-off
 * (default 04:00 Asia/Dhaka, branch-configurable).
 */
class BusinessDate
{
    public static function forBranch(Branch $branch, ?CarbonImmutable $at = null): string
    {
        $tz = $branch->timezone ?: 'Asia/Dhaka';
        $cutoff = trim((string) ($branch->business_day_cutoff ?: '04:00:00'));
        if (strlen($cutoff) === 5) {
            $cutoff .= ':00';
        }
        $now = ($at ?? CarbonImmutable::now())->setTimezone($tz);

        return $now->format('H:i:s') < substr($cutoff, 0, 8)
            ? $now->subDay()->toDateString()
            : $now->toDateString();
    }
}
