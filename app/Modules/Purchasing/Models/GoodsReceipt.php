<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One delivery against a purchase order (plan 5.1). A PO
 * accepts any number of partial receipts until cumulative
 * accepted quantity reaches the ordered quantity.
 *
 * @property int $purchase_order_id
 * @property int $supplier_id
 * @property Carbon $received_at
 */
class GoodsReceipt extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'purchase_order_id', 'supplier_id',
        'received_by_membership_id', 'received_at', 'supplier_invoice_no',
        'idempotency_key', 'payload_hash',
    ];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /** @return HasMany<GoodsReceiptLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class)->orderBy('id');
    }
}
