<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Append-only supplier credit ledger (plan 5.2): the credit
 * balance is always derivable from entries, never a mutable
 * balance field. Damaged goods grant credit here.
 *
 * @property int $supplier_id
 * @property string $entry_type
 * @property int $amount_paisa
 */
class SupplierCreditLedgerEntry extends Model
{
    use BelongsToTenant;

    protected $table = 'supplier_credit_ledger';

    protected $fillable = [
        'tenant_id', 'supplier_id', 'entry_type', 'amount_paisa',
        'source_type', 'source_id', 'idempotency_key', 'payload_hash',
    ];

    protected function casts(): array
    {
        return ['amount_paisa' => 'integer'];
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
}
