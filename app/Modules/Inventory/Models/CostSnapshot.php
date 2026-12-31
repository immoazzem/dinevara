<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Historical reference cost for one ingredient at a period
 * close (plan 6.1). Append-only: a closed period's
 * theoretical cost must reproduce forever.
 *
 * @property int|null $reference_cost_micro
 * @property int $closing_quantity_milli
 * @property int|null $closing_value_paisa
 * @property Carbon $computed_at
 */
class CostSnapshot extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'ingredient_id', 'period_start', 'period_end',
        'reference_cost_micro', 'closing_quantity_milli', 'closing_value_paisa',
        'closed_by_membership_id', 'computed_at',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'reference_cost_micro' => 'integer',
            'closing_quantity_milli' => 'integer',
            'closing_value_paisa' => 'integer',
            'computed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        $guard = fn () => throw new RuntimeException(
            'Cost snapshots are append-only; a closed period cannot be rewritten.'
        );
        static::updating($guard);
        static::deleting($guard);
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
