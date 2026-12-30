<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Supplier return against one goods receipt line (plan 5.2):
 * the on-hand part leaves the batch by a `return` movement,
 * the consumed part is a cost variance, and the return grants
 * supplier credit at the batch cumulative proportional value.
 * Append-only evidence.
 *
 * @property int $quantity_milli
 * @property int $physical_milli
 * @property int $consumed_milli
 * @property int $credit_amount_paisa
 * @property int $physical_value_paisa
 * @property int $variance_value_paisa
 * @property string $status
 * @property string|null $debit_reference
 * @property Carbon $returned_at
 */
class SupplierReturn extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'supplier_id', 'goods_receipt_line_id',
        'purchase_order_line_id', 'batch_id', 'quantity_milli',
        'physical_milli', 'consumed_milli', 'credit_amount_paisa',
        'physical_value_paisa', 'variance_value_paisa', 'reason', 'status',
        'debit_reference', 'recorded_by_membership_id', 'returned_at',
        'idempotency_key', 'payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'quantity_milli' => 'integer', 'physical_milli' => 'integer',
            'consumed_milli' => 'integer', 'credit_amount_paisa' => 'integer',
            'physical_value_paisa' => 'integer', 'variance_value_paisa' => 'integer',
            'returned_at' => 'datetime',
        ];
    }

    /** Append-only evidence; migration 000036 triggers mirror this for bulk writes. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new RuntimeException('Supplier returns are append-only.'));
        static::deleting(fn () => throw new RuntimeException('Supplier returns are append-only.'));
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<GoodsReceiptLine, $this> */
    public function goodsReceiptLine(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptLine::class);
    }

    /** @return BelongsTo<PurchaseOrderLine, $this> */
    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    /** @return BelongsTo<StockBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'batch_id');
    }
}
