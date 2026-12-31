<?php

namespace App\Modules\Ordering\Models;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Kitchen\Models\KitchenTicket;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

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

    /**
     * Every live (non-voided) invoice covering this order —
     * direct order invoices plus session/split invoices linked
     * through their lines, oldest first. Online collection,
     * handover and tracking must aggregate these, never pick
     * the first invoice (QA round 5 P1-1).
     *
     * @return Collection<int, Invoice>
     */
    public function liveInvoices(): Collection
    {
        $invoiceIds = Invoice::query()
            ->where('status', '!=', 'voided')
            ->where(function ($q) {
                $q->where('order_id', $this->id)
                    ->orWhereHas('lines', fn ($l) => $l->whereIn('order_item_id', $this->items()->select('id')));
            })
            ->pluck('id');

        return Invoice::query()->whereIn('id', $invoiceIds)->orderBy('id')->get();
    }

    /**
     * Aggregate settlement across every live invoice covering
     * this order — direct order invoices plus session/split
     * invoices linked through their lines (QA round 4 P1-5).
     *
     * @return array{invoices: int, balance_minor: int, net_paid_minor: int, credit_applied_minor: int, written_off_minor: int, refunded_minor: int, uncovered_minor: int, status: string}
     */
    public function settlement(): array
    {
        $invoices = $this->liveInvoices();
        $invoiceIds = $invoices->pluck('id');
        $balance = (int) $invoices->sum('balance_minor_cache');
        // Paid cache is collected cash only; credit/write-off
        // settlement is reported as its own component.
        $netPaid = (int) $invoices->sum('paid_minor_cache');
        $creditApplied = (int) $invoices->sum(fn (Invoice $invoice) => $invoice->netCreditAppliedMinor());
        $writtenOff = (int) $invoices->sum(fn (Invoice $invoice) => $invoice->netWrittenOffMinor());
        $refunded = (int) DB::table('refunds')->whereIn('invoice_id', $invoiceIds)->where('status', 'paid')->sum('amount_minor');

        $chargeable = (int) $this->items()->whereNull('voided_at')->where('line_total_minor', '>', 0)->sum('line_total_minor');
        $covered = (int) DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->whereIn('invoice_lines.order_item_id', $this->items()->select('id'))
            ->where('invoices.status', '!=', 'voided')
            ->sum('invoice_lines.line_total_minor');
        $uncovered = max(0, $chargeable - $covered);

        $status = match (true) {
            $invoices->isEmpty() => 'unpaid',
            $balance === 0 && $uncovered === 0 && $refunded > 0 && $netPaid === 0 && $creditApplied === 0 && $writtenOff === 0 => 'refunded',
            $balance === 0 && $uncovered === 0 && $refunded > 0 => 'partially_paid',
            $balance === 0 && $uncovered === 0 => 'paid',
            $netPaid > 0 || $creditApplied > 0 || $writtenOff > 0 || $refunded > 0 => 'partially_paid',
            default => 'unpaid',
        };

        return [
            'invoices' => $invoices->count(),
            'balance_minor' => $balance,
            'net_paid_minor' => $netPaid,
            'credit_applied_minor' => $creditApplied,
            'written_off_minor' => $writtenOff,
            'refunded_minor' => $refunded,
            'uncovered_minor' => $uncovered,
            'status' => $status,
        ];
    }

    public function refreshPaymentStatusCache(): void
    {
        $status = $this->settlement()['status'];
        if ($status !== $this->payment_status_cache) {
            $this->forceFill(['payment_status_cache' => $status])->save();
        }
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
