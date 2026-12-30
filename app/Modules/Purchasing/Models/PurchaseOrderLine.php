<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One ordered ingredient with its immutable unit-price
 * snapshot (plan 5.1). received_milli is cumulative accepted
 * stock; damaged_milli cumulative damaged deliveries.
 *
 * @property int $purchase_order_id
 * @property int $ingredient_id
 * @property int $ordered_milli
 * @property int $unit_price_micro
 * @property int $line_value_paisa
 * @property int $received_milli
 * @property int $damaged_milli
 */
class PurchaseOrderLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'purchase_order_id', 'ingredient_id', 'ordered_milli',
        'unit_price_micro', 'line_value_paisa', 'received_milli', 'damaged_milli', 'returned_milli',
    ];

    protected function casts(): array
    {
        return [
            'ordered_milli' => 'integer', 'unit_price_micro' => 'integer',
            'line_value_paisa' => 'integer', 'received_milli' => 'integer',
            'damaged_milli' => 'integer', 'returned_milli' => 'integer',
        ];
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
