<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Exactly one deduction per order item (plan 3.2), posted in the
 * same transaction as the served transition.
 *
 * @property string $status pending|posted|shortage|no_recipe
 * @property int|null $total_cost_paisa
 */
class StockDeduction extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'order_item_id', 'recipe_version_id', 'status',
        'total_cost_paisa', 'idempotency_key', 'payload_hash', 'actor_membership_id', 'posted_at',
    ];

    protected function casts(): array
    {
        return ['total_cost_paisa' => 'integer', 'posted_at' => 'datetime'];
    }

    /** @return BelongsTo<OrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /** @return BelongsTo<RecipeVersion, $this> */
    public function recipeVersion(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class);
    }

    /** @return HasMany<StockAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(StockAllocation::class, 'deduction_id');
    }

    /** @return HasMany<StockShortage, $this> */
    public function shortages(): HasMany
    {
        return $this->hasMany(StockShortage::class, 'deduction_id');
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'deduction_id');
    }
}
