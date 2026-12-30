<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uncovered deduction quantity (plan 4.1): preserved and
 * reported, never silently clamped. A later receipt does not
 * auto-resolve it; resolution is an explicit manager action
 * (accept variance or allocate later stock, plan 4.1).
 *
 * @property int $ingredient_id
 * @property int $quantity_milli
 * @property string $status
 */
class StockShortage extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'deduction_id', 'ingredient_id', 'quantity_milli',
        'status', 'resolved_by_movement_id', 'resolved_by_membership_id', 'resolved_at',
        'resolution_mode', 'resolution_reason', 'resolution_idempotency_key', 'resolution_payload_hash',
    ];

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer', 'resolved_at' => 'datetime'];
    }

    /** @return BelongsTo<StockDeduction, $this> */
    public function deduction(): BelongsTo
    {
        return $this->belongsTo(StockDeduction::class, 'deduction_id');
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
