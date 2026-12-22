<?php

namespace App\Modules\Floor\Models;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $status
 * @property int $table_id
 * @property int $branch_id
 * @property int $tenant_id
 * @property int $guest_count
 * @property int $version
 */
class TableSession extends Model
{
    use BelongsToTenant;

    public const ACTIVE_STATUSES = ['open', 'bill_requested', 'settling'];

    protected $fillable = [
        'tenant_id', 'branch_id', 'table_id', 'reservation_id', 'business_date', 'status',
        'guest_count', 'opened_by_membership_id', 'opened_at', 'closed_at', 'source',
    ];

    protected function casts(): array
    {
        return ['business_date' => 'date', 'opened_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** @return BelongsTo<DiningTable, $this> */
    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'table_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(TenantMembership::class, 'opened_by_membership_id');
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function hasUnpaidInvoices(): bool
    {
        return $this->invoices()
            ->where('status', '!=', 'voided')
            ->where('balance_minor_cache', '>', 0)
            ->exists();
    }

    /**
     * Chargeable items not yet covered by valid invoice lines
     * (v1 release corrective, 2026-12-22): every non-voided item
     * with a positive line total on a non-cancelled order must be
     * covered, paisa for paisa, by invoice lines on non-voided
     * invoices before normal closure. Even-split shares sum to
     * the item total, item-split and full invoices cover it
     * whole; a voided invoice satisfies nothing. Zero-price
     * (complimentary-equivalent) lines need no coverage — there
     * is no separate complimentary flag in the schema.
     *
     * @return array<int, array{item_id: int, uncovered_minor: int}>
     */
    public function uncoveredChargeableItems(): array
    {
        $items = OrderItem::query()
            ->whereIn('order_id', $this->orders()->where('order_status', '!=', 'cancelled')->select('id'))
            ->whereNull('voided_at')
            ->where('line_total_minor', '>', 0)
            ->orderBy('id')
            ->get(['id', 'line_total_minor']);
        if ($items->isEmpty()) {
            return [];
        }

        $covered = InvoiceLine::query()
            ->whereIn('order_item_id', $items->pluck('id'))
            ->whereHas('invoice', fn ($q) => $q->where('status', '!=', 'voided'))
            ->groupBy('order_item_id')
            ->selectRaw('order_item_id, SUM(line_total_minor) as covered_minor')
            ->pluck('covered_minor', 'order_item_id');

        $uncovered = [];
        foreach ($items as $item) {
            $shortfall = (int) $item->line_total_minor - (int) ($covered[$item->id] ?? 0);
            if ($shortfall > 0) {
                $uncovered[] = ['item_id' => (int) $item->id, 'uncovered_minor' => $shortfall];
            }
        }

        return $uncovered;
    }

    public function hasCompleteFinancialCoverage(): bool
    {
        return $this->uncoveredChargeableItems() === [];
    }

    /**
     * Spec 8.2: fulfilment is terminal when every order is fully served
     * or commercially finished (completed/cancelled). A session with no
     * orders is trivially terminal.
     */
    public function fulfilmentTerminal(): bool
    {
        return ! $this->orders()
            ->whereNotIn('order_status', ['completed', 'cancelled'])
            ->where('fulfilment_status', '!=', 'served')
            ->exists();
    }

    /** @return HasMany<TableSessionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(TableSessionEvent::class);
    }

    /** True when this session was merged into another session. */
    public function wasMergedOut(): bool
    {
        return $this->events()->where('event', 'merged_out')->exists();
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function recordEvent(string $event, ?int $fromTableId = null, ?int $toTableId = null, ?int $actorMembershipId = null, array $meta = []): void
    {
        $this->events()->create([
            'tenant_id' => $this->tenant_id,
            'branch_id' => $this->branch_id,
            'event' => $event,
            'from_table_id' => $fromTableId,
            'to_table_id' => $toTableId,
            'actor_membership_id' => $actorMembershipId,
            'meta' => $meta ?: null,
            'created_at' => now(),
        ]);
    }
}
