<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One ingredient quantity on a branch transfer (plan 4.5).
 *
 * @property int $stock_transfer_id
 * @property int $ingredient_id
 * @property int $quantity_milli
 */
class StockTransferLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'stock_transfer_id', 'ingredient_id', 'quantity_milli',
    ];

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer'];
    }

    /** @return BelongsTo<StockTransfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    /** @return HasMany<StockTransferAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(StockTransferAllocation::class)->orderBy('id');
    }
}
