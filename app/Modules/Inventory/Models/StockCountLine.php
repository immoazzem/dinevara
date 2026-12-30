<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One ingredient line of a stock count (plan 4.4): expected
 * snapshot at open, counted quantity at submission, variance
 * and value snapshots, and the adjustment actually posted at
 * approval after reconciling post-snapshot movements.
 * `active_key` is "branch:ingredient" while the count is in
 * flight (open/submitted) under a unique index — at most one
 * in-flight count per branch+ingredient.
 *
 * @property int $stock_count_id
 * @property int $branch_id
 * @property int $ingredient_id
 * @property int $expected_milli
 * @property int $snapshot_movement_id
 * @property int|null $counted_milli
 * @property int|null $expected_at_submit_milli
 * @property int|null $variance_milli
 * @property int|null $variance_value_paisa
 * @property int|null $counted_value_paisa
 * @property int|null $expected_at_approval_milli
 * @property int|null $adjustment_milli
 * @property int|null $adjustment_value_paisa
 * @property string|null $active_key
 */
class StockCountLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'stock_count_id', 'branch_id', 'ingredient_id',
        'expected_milli', 'snapshot_movement_id', 'counted_milli',
        'submitted_movement_id', 'expected_at_submit_milli',
        'variance_milli', 'variance_value_paisa', 'counted_value_paisa',
        'expected_at_approval_milli', 'adjustment_milli',
        'adjustment_value_paisa', 'active_key',
    ];

    protected function casts(): array
    {
        return [
            'expected_milli' => 'integer',
            'snapshot_movement_id' => 'integer',
            'counted_milli' => 'integer',
            'submitted_movement_id' => 'integer',
            'expected_at_submit_milli' => 'integer',
            'variance_milli' => 'integer',
            'variance_value_paisa' => 'integer',
            'counted_value_paisa' => 'integer',
            'expected_at_approval_milli' => 'integer',
            'adjustment_milli' => 'integer',
            'adjustment_value_paisa' => 'integer',
        ];
    }

    /** @return BelongsTo<StockCount, $this> */
    public function count(): BelongsTo
    {
        return $this->belongsTo(StockCount::class, 'stock_count_id');
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
