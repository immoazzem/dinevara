<?php

namespace App\Modules\Billing\Models;

use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * Append-only customer credit ledger (plan 7): grants
 * (overpayment / credit note), applications to an invoice and
 * reversals. The customer's credit balance is always derived
 * from entries, never a mutable balance field.
 *
 * @property int $customer_id
 * @property int $branch_id
 * @property string $entry_type
 * @property int $amount_minor
 * @property int|null $invoice_id
 * @property int|null $source_payment_id
 * @property int|null $reversal_of_id
 * @property int|null $actor_membership_id
 */
class CreditLedgerEntry extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'customer_id', 'entry_type', 'amount_minor',
        'invoice_id', 'source_payment_id', 'reversal_of_id', 'reason',
        'actor_membership_id', 'idempotency_key', 'payload_hash',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    /** Append-only evidence; migration 000039 triggers mirror this for bulk writes. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new RuntimeException('Credit ledger entries are append-only.'));
        static::deleting(fn () => throw new RuntimeException('Credit ledger entries are append-only.'));
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<CreditLedgerEntry, $this> */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(CreditLedgerEntry::class, 'reversal_of_id');
    }

    /** @return HasMany<CreditLedgerEntry, $this> */
    public function reversals(): HasMany
    {
        return $this->hasMany(CreditLedgerEntry::class, 'reversal_of_id');
    }
}
