<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Marker that one branch food-cost period was closed and
 * its cost-snapshot set captured atomically (plan 6.1).
 * The marker — not the presence of snapshot rows — is what
 * makes a period closed: a period with no ingredients
 * closes with an empty snapshot set, and snapshot rows
 * without a marker are a partial capture, never a close.
 * Append-only evidence, like the snapshots themselves.
 *
 * @property Carbon $computed_at
 */
class FoodCostPeriodClose extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'period_start', 'period_end',
        'closed_by_membership_id', 'computed_at',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'computed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        $guard = fn () => throw new RuntimeException(
            'Food-cost period closes are append-only; a closed period cannot be rewritten.'
        );
        static::updating($guard);
        static::deleting($guard);
    }
}
