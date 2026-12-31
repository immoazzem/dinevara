<?php

namespace App\Modules\Billing\Models;

use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Ordering\Models\Order;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @property string $status
 * @property int $total_minor
 * @property int $paid_minor_cache
 * @property int $balance_minor_cache
 * @property int $version
 * @property int $invoice_no
 * @property int|null $loyalty_customer_id
 */
class Invoice extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'table_session_id', 'order_id', 'loyalty_customer_id', 'superseded_by_invoice_id', 'business_date',
        'invoice_no', 'status', 'subtotal_minor', 'discount_minor', 'service_charge_minor',
        'vat_minor', 'delivery_fee_minor', 'loyalty_points_redeemed', 'loyalty_discount_minor', 'total_minor', 'paid_minor_cache', 'balance_minor_cache', 'issued_at',
        'voided_at', 'void_reason', 'tenant_name_snapshot', 'branch_name_snapshot',
        'currency_snapshot', 'vat_rate_snapshot', 'vat_mode_snapshot',
        'service_charge_rate_snapshot', 'customer_label_snapshot', 'receipt_footer_snapshot',
    ];

    protected function casts(): array
    {
        return ['business_date' => 'date', 'issued_at' => 'datetime', 'voided_at' => 'datetime'];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<TableSession, $this> */
    /** @return BelongsTo<TableSession, $this> */
    public function tableSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function loyaltyCustomerRelation(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'loyalty_customer_id');
    }

    /**
     * The customer loyalty points attach to: the explicit loyalty
     * customer pinned at issue time, else the unambiguous customer
     * behind the bill. On a shared table with several customers
     * and no explicit selection this returns null — points are
     * never attributed to an arbitrary guest.
     */
    public function loyaltyCustomer(): ?Customer
    {
        if ($this->loyalty_customer_id !== null) {
            return $this->loyaltyCustomerRelation()->first();
        }

        return $this->customer();
    }

    /** The unambiguous customer behind this invoice, if there is one. */
    public function customer(): ?Customer
    {
        if ($this->order_id !== null) {
            return $this->order()->first()?->customer()->first();
        }
        if ($this->table_session_id !== null) {
            $customerIds = Order::query()
                ->where('table_session_id', $this->table_session_id)
                ->whereNotNull('customer_id')
                ->distinct()
                ->pluck('customer_id');
            if ($customerIds->count() === 1) {
                return Customer::query()->find($customerIds->first());
            }
        }

        return null;
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /** @return HasMany<CreditLedgerEntry, $this> */
    public function creditEntries(): HasMany
    {
        return $this->hasMany(CreditLedgerEntry::class);
    }

    /** @return HasMany<OutstandingFollowup, $this> */
    public function outstandingFollowups(): HasMany
    {
        return $this->hasMany(OutstandingFollowup::class);
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /** Net customer credit applied to this invoice (separate from cash paid). */
    public function netCreditAppliedMinor(): int
    {
        if (! Schema::hasTable('credit_ledger_entries')) {
            return 0;
        }
        $applied = (int) DB::table('credit_ledger_entries')
            ->where('tenant_id', $this->tenant_id)
            ->where('invoice_id', $this->id)->where('entry_type', 'credit_applied')->sum('amount_minor');
        $reversed = (int) DB::table('credit_ledger_entries')
            ->join('credit_ledger_entries as original', 'original.id', '=', 'credit_ledger_entries.reversal_of_id')
            ->where('credit_ledger_entries.tenant_id', $this->tenant_id)
            ->where('credit_ledger_entries.invoice_id', $this->id)
            ->where('credit_ledger_entries.entry_type', 'credit_reversed')
            ->where('original.entry_type', 'credit_applied')
            ->sum('credit_ledger_entries.amount_minor');

        return $applied - $reversed;
    }

    /** Net owner write-off against this invoice (separate from cash paid). */
    public function netWrittenOffMinor(): int
    {
        if (! Schema::hasTable('outstanding_followups')) {
            return 0;
        }

        return (int) DB::table('outstanding_followups')
            ->where('tenant_id', $this->tenant_id)
            ->where('invoice_id', $this->id)->where('entry_type', 'writeoff')->sum('amount_minor')
            - (int) DB::table('outstanding_followups')
                ->where('tenant_id', $this->tenant_id)
                ->where('invoice_id', $this->id)->where('entry_type', 'writeoff_reversal')->sum('amount_minor');
    }

    /**
     * Paid cache is net money actually collected (allocations
     * minus paid refunds) ONLY. Customer credit and write-offs
     * settle the collectible balance, but they are not cash:
     * counting them as paid would inflate collected reports and
     * loyalty earn, so they stay separate ledger components.
     * Balance derives from gross allocations plus those
     * components; refunds return money already received and do
     * not reopen the bill (spec 8.5, corrective pass).
     */
    public function refreshPaymentCache(): void
    {
        $allocated = (int) $this->allocations()->sum('amount_minor');
        $refunded = (int) $this->refunds()->where('status', 'paid')->sum('amount_minor');
        $creditApplied = $this->netCreditAppliedMinor();
        $writtenOff = $this->netWrittenOffMinor();
        $paid = max(0, $allocated - $refunded);
        $balance = max(0, $this->total_minor - $allocated - $creditApplied - $writtenOff);

        $status = $this->status;
        if (! in_array($status, ['voided'], true)) {
            $status = match (true) {
                // Refunded means nothing remains settled by any
                // component: a partial collection refunded in
                // full (100 paid 40, refunded 40) still has 60
                // outstanding, and credit/write-off settlement
                // after a refund is not a full refund.
                $refunded > 0 && $paid === 0 && $creditApplied === 0 && $writtenOff === 0 && $balance === 0 => 'refunded',
                $refunded > 0 => 'partially_refunded',
                $balance === 0 && $writtenOff > 0 && $creditApplied === 0 => 'written_off',
                $balance === 0 => 'paid',
                $paid > 0 || $creditApplied > 0 || $writtenOff > 0 => 'partially_paid',
                default => 'issued',
            };
        }

        $this->forceFill([
            'paid_minor_cache' => $paid,
            'balance_minor_cache' => $balance,
            'status' => $status,
            'version' => $this->version + 1,
        ])->save();

        // Aggregate order payment status across EVERY live
        // invoice covering the order (QA round 4 P1-5): policy A
        // and splits put one order on several invoices, so one
        // invoice must never write the whole order's status.
        // Order rows are locked in ID order (deterministic
        // hierarchy: cash session -> payment -> invoice -> refund
        // -> orders ID order -> customers ID order).
        $orderIds = collect([$this->order_id])
            ->merge($this->lines()->join('order_items', 'order_items.id', '=', 'invoice_lines.order_item_id')->pluck('order_items.order_id'))
            ->filter()->unique()->sort()->values();
        foreach ($orderIds as $orderId) {
            $order = Order::query()->lockForUpdate()->find($orderId);
            $order?->refreshPaymentStatusCache();
        }
    }
}
