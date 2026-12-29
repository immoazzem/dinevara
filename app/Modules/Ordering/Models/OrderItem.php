<?php

namespace App\Modules\Ordering\Models;

use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Inventory\Models\RecipeVersion;
use App\Modules\Menu\Models\Product;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $fulfilment_status
 * @property int $qty
 * @property int $line_total_minor
 * @property string $station
 * @property int $residual_minor transient POS residual (not a column)
 * @property int $covered_minor transient POS coverage (not a column)
 */
class OrderItem extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'order_id', 'product_id', 'name_snapshot_en', 'name_snapshot_bn',
        'unit_price_minor_snapshot', 'qty', 'line_total_minor', 'fulfilment_status',
        'station', 'note', 'served_at', 'voided_at', 'recipe_version_id',
    ];

    protected function casts(): array
    {
        return ['served_at' => 'datetime', 'voided_at' => 'datetime', 'line_total_minor' => 'integer'];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<RecipeVersion, $this> */
    public function recipeVersion(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class);
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function invoiceLines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }

    /** @return HasMany<OrderItemModifier, $this> */
    public function modifiers(): HasMany
    {
        return $this->hasMany(OrderItemModifier::class);
    }
}
