<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/** A tenant supplier (plan 5.1). Inactive suppliers take no new orders. */
class Supplier extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'name', 'contact', 'is_active', 'idempotency_key', 'payload_hash'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** Name/contact/active stay editable; identity and idempotency evidence do not. */
    protected static function booted(): void
    {
        static::updating(function (Supplier $supplier) {
            if ($supplier->isDirty(['tenant_id', 'idempotency_key', 'payload_hash'])) {
                throw new RuntimeException('Supplier identity is immutable.');
            }
        });
    }

    /** @return HasMany<PurchaseOrder, $this> */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    /** @return HasMany<SupplierCreditLedgerEntry, $this> */
    public function creditEntries(): HasMany
    {
        return $this->hasMany(SupplierCreditLedgerEntry::class, 'supplier_id');
    }
}
