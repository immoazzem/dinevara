<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A received quantity of one ingredient at one branch (plan 3.1).
 * batch_value_paisa is the preserved receipt value; allocation
 * costs use cumulative proportional rounding against it, never
 * a re-derived unit cost (plan 1.3).
 *
 * @property int $branch_id
 * @property int $ingredient_id
 * @property int $quantity_milli
 * @property int $remaining_milli
 * @property int $allocated_milli
 * @property int $unit_cost_micro
 * @property int $batch_value_paisa
 * @property int $allocated_value_paisa
 * @property string $status
 * @property Carbon|null $expiry_date
 * @property Carbon|null $expires_at
 * @property Carbon $received_at
 */
class StockBatch extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'ingredient_id', 'received_at', 'expiry_date', 'expires_at',
        'quantity_milli', 'remaining_milli', 'allocated_milli', 'unit_cost_micro',
        'batch_value_paisa', 'allocated_value_paisa', 'source_type', 'source_id',
        'source_batch_id', 'transfer_allocation_id',
        'status', 'version', 'idempotency_key', 'payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'expiry_date' => 'date:Y-m-d',
            'expires_at' => 'datetime',
            'quantity_milli' => 'integer',
            'remaining_milli' => 'integer',
            'allocated_milli' => 'integer',
            'unit_cost_micro' => 'integer',
            'batch_value_paisa' => 'integer',
            'allocated_value_paisa' => 'integer',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    /** @return HasMany<StockAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(StockAllocation::class, 'batch_id');
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'batch_id');
    }
}
