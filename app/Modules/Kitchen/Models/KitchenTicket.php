<?php

namespace App\Modules\Kitchen\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Ordering\Models\Order;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $status
 * @property string $station
 */
class KitchenTicket extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'order_id', 'table_session_id', 'station',
        'status', 'priority', 'fired_at', 'ready_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return ['fired_at' => 'datetime', 'ready_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<TableSession, $this> */
    public function tableSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class);
    }

    /** @return HasMany<KitchenTicketItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(KitchenTicketItem::class);
    }
}
