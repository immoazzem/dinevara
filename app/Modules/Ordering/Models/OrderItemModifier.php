<?php

namespace App\Modules\Ordering\Models;

use App\Modules\Menu\Models\Modifier;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItemModifier extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'order_item_id', 'modifier_id', 'name_snapshot', 'price_delta_minor_snapshot'];

    /** @return BelongsTo<OrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /** @return BelongsTo<Modifier, $this> */
    public function modifier(): BelongsTo
    {
        return $this->belongsTo(Modifier::class);
    }
}
