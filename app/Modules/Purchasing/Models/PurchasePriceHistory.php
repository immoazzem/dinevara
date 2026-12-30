<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Append-only purchase price history (plan 5.2): every
 * accepted receipt line appends a row; corrections are new
 * rows referencing the corrected row. Updates and deletes
 * are refused at the model layer.
 *
 * @property int $ingredient_id
 * @property int $supplier_id
 * @property int $unit_cost_micro
 * @property Carbon $effective_at
 */
class PurchasePriceHistory extends Model
{
    use BelongsToTenant;

    protected $table = 'purchase_price_history';

    protected $fillable = [
        'tenant_id', 'ingredient_id', 'supplier_id', 'unit_cost_micro',
        'effective_at', 'goods_receipt_id', 'correction_of_id',
    ];

    protected function casts(): array
    {
        return ['unit_cost_micro' => 'integer', 'effective_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new RuntimeException('Purchase price history is append-only.'));
        static::deleting(fn () => throw new RuntimeException('Purchase price history is append-only.'));
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
