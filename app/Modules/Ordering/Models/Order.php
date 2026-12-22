<?php

namespace App\Modules\Ordering\Models;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Kitchen\Models\KitchenTicket;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $order_status
 * @property string $fulfilment_status
 * @property string $payment_status_cache
 * @property int $version
 * @property int $branch_id
 * @property int|null $table_session_id
 */
class Order extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'table_session_id', 'customer_id', 'delivery_zone_id', 'delivery_fee_minor', 'delivery_address', 'tracking_token', 'channel', 'type', 'business_date',
        'order_status', 'fulfilment_status', 'payment_status_cache', 'idempotency_key',
        'placed_by_membership_id', 'guest_name', 'guest_phone', 'notes', 'placed_at',
    ];

    protected function casts(): array
    {
        return ['business_date' => 'date', 'placed_at' => 'datetime'];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<DeliveryZone, $this> */
    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<TableSession, $this> */
    public function tableSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class);
    }

    /** @return BelongsTo<TenantMembership, $this> */
    public function placedBy(): BelongsTo
    {
        return $this->belongsTo(TenantMembership::class, 'placed_by_membership_id');
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** @return HasMany<OrderEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class);
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** @return HasMany<KitchenTicket, $this> */
    public function kitchenTickets(): HasMany
    {
        return $this->hasMany(KitchenTicket::class);
    }

    public function subtotalMinor(): int
    {
        return (int) $this->items()->whereNull('voided_at')->sum('line_total_minor');
    }

    public function recordEvent(string $event, ?string $actor = null, array $meta = []): void
    {
        $this->events()->create([
            'tenant_id' => $this->tenant_id,
            'event' => $event,
            'actor' => $actor,
            'meta' => $meta ?: null,
            'created_at' => now(),
        ]);
    }

    /** Roll item states up into the order-level fulfilment status (spec 8.1). */
    public function refreshFulfilment(): void
    {
        $items = $this->items()->whereNull('voided_at')->get();
        if ($items->isEmpty()) {
            return;
        }

        $statuses = $items->pluck('fulfilment_status');
        $status = match (true) {
            $statuses->every(fn ($s) => $s === 'served') => 'served',
            $statuses->contains('served') => 'partially_served',
            $statuses->every(fn ($s) => in_array($s, ['ready', 'served'], true)) => 'ready',
            $statuses->contains('ready') => 'partially_ready',
            $statuses->contains('preparing') => 'preparing',
            default => 'queued',
        };

        if ($status !== $this->fulfilment_status) {
            $this->forceFill(['fulfilment_status' => $status, 'version' => $this->version + 1])->save();
            $this->recordEvent('fulfilment_changed', null, ['to' => $status]);
        }
    }
}
