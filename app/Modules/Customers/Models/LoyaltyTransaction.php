<?php

namespace App\Modules\Customers\Models;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Ordering\Models\Order;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoyaltyTransaction extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'customer_id', 'order_id', 'invoice_id', 'refund_id',
        'points_delta', 'award_rate_snapshot', 'reason',
    ];

    protected function casts(): array
    {
        return ['points_delta' => 'integer', 'award_rate_snapshot' => 'integer'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
