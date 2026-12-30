<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Purchase order (plan 5.1): draft -> ordered ->
 * partially_received -> received, or cancelled before any
 * receipt. Status derives from cumulative accepted quantities.
 *
 * @property int $branch_id
 * @property int $supplier_id
 * @property string $status
 * @property Carbon|null $ordered_at
 */
class PurchaseOrder extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'supplier_id', 'status', 'supplier_invoice_no',
        'created_by_membership_id', 'ordered_by_membership_id', 'cancelled_by_membership_id',
        'ordered_at', 'cancelled_at', 'cancel_reason',
        'create_idempotency_key', 'create_payload_hash',
        'order_idempotency_key', 'order_payload_hash',
        'cancel_idempotency_key', 'cancel_payload_hash', 'version',
    ];

    protected function casts(): array
    {
        return ['ordered_at' => 'datetime', 'cancelled_at' => 'datetime', 'version' => 'integer'];
    }

    /**
     * Identity and snapshot fields never change; the supplier
     * invoice may be filled in once (first receipt) but never
     * replaced, and order/cancel evidence is write-once.
     * Status, version and cumulative line quantities are the
     * moving parts. Migration 000035 triggers mirror this.
     */
    protected static function booted(): void
    {
        static::updating(function (PurchaseOrder $po) {
            if ($po->isDirty([
                'tenant_id', 'branch_id', 'supplier_id',
                'created_by_membership_id',
                'create_idempotency_key', 'create_payload_hash',
            ])) {
                throw new RuntimeException('Purchase order identity is immutable.');
            }
            foreach ([
                'supplier_invoice_no',
                'ordered_by_membership_id', 'ordered_at',
                'order_idempotency_key', 'order_payload_hash',
                'cancelled_by_membership_id', 'cancelled_at', 'cancel_reason',
                'cancel_idempotency_key', 'cancel_payload_hash',
            ] as $field) {
                if ($po->getOriginal($field) !== null && $po->isDirty($field)) {
                    throw new RuntimeException('Purchase order evidence is write-once.');
                }
            }
        });
        static::deleting(function (PurchaseOrder $po) {
            if (! in_array($po->status, ['draft', 'cancelled'], true) || $po->ordered_at !== null) {
                throw new RuntimeException('An ordered purchase order cannot be deleted.');
            }
        });
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<PurchaseOrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class)->orderBy('ingredient_id');
    }

    /** @return HasMany<GoodsReceipt, $this> */
    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class)->orderBy('id');
    }
}
