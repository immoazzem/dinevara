<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * Append-only supplier credit ledger (plan 5.2): the credit
 * balance is always derivable from entries, never a mutable
 * balance field. Damaged goods and supplier returns grant
 * credit; application settles a future purchase payable and
 * reversal undoes a grant/application by a new entry (P3-03b).
 *
 * @property int $supplier_id
 * @property string $entry_type
 * @property int $amount_paisa
 * @property string|null $payable_reference
 * @property int|null $payable_amount_paisa
 * @property int|null $reversal_of_id
 * @property int|null $actor_membership_id
 */
class SupplierCreditLedgerEntry extends Model
{
    use BelongsToTenant;

    protected $table = 'supplier_credit_ledger';

    protected $fillable = [
        'tenant_id', 'supplier_id', 'entry_type', 'amount_paisa',
        'source_type', 'source_id', 'payable_reference',
        'payable_amount_paisa', 'reversal_of_id', 'reason',
        'actor_membership_id',
        'idempotency_key', 'payload_hash',
    ];

    protected function casts(): array
    {
        return ['amount_paisa' => 'integer', 'payable_amount_paisa' => 'integer'];
    }

    /** Append-only evidence; migration 000035 triggers mirror this for bulk writes. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new RuntimeException('Supplier credit ledger entries are append-only.'));
        static::deleting(fn () => throw new RuntimeException('Supplier credit ledger entries are append-only.'));
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<SupplierCreditLedgerEntry, $this> */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(SupplierCreditLedgerEntry::class, 'reversal_of_id');
    }

    /** @return HasMany<SupplierCreditLedgerEntry, $this> */
    public function reversals(): HasMany
    {
        return $this->hasMany(SupplierCreditLedgerEntry::class, 'reversal_of_id');
    }
}
