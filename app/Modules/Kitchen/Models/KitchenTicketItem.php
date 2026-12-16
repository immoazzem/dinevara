<?php

namespace App\Modules\Kitchen\Models;

use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property string $status */
class KitchenTicketItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'kitchen_ticket_id', 'order_item_id', 'qty', 'status', 'started_at', 'ready_at'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ready_at' => 'datetime'];
    }

    /** @return BelongsTo<KitchenTicket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(KitchenTicket::class, 'kitchen_ticket_id');
    }

    /** @return BelongsTo<OrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
