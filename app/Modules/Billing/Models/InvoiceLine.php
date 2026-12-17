<?php

namespace App\Modules\Billing\Models;

use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'invoice_id', 'order_item_id', 'description_snapshot',
        'modifiers_snapshot', 'qty', 'unit_price_minor', 'line_total_minor',
        'discount_minor', 'vat_minor',
    ];

    protected function casts(): array
    {
        return ['modifiers_snapshot' => 'array'];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<OrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
