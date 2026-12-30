<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Delivered split for one PO line (plan 5.2): accepted
 * creates a batch, damaged never enters stock and grants
 * supplier credit from the price snapshot.
 *
 * @property int $accepted_milli
 * @property int $damaged_milli
 * @property int $accepted_value_paisa
 * @property int $damaged_credit_paisa
 */
class GoodsReceiptLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'goods_receipt_id', 'purchase_order_line_id',
        'received_milli', 'accepted_milli', 'damaged_milli',
        'accepted_value_paisa', 'damaged_credit_paisa', 'batch_id',
    ];

    protected function casts(): array
    {
        return [
            'received_milli' => 'integer', 'accepted_milli' => 'integer',
            'damaged_milli' => 'integer', 'accepted_value_paisa' => 'integer',
            'damaged_credit_paisa' => 'integer',
        ];
    }

    /** Append-only evidence; migration 000035 triggers mirror this for bulk writes. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new RuntimeException('Goods receipt lines are append-only.'));
        static::deleting(fn () => throw new RuntimeException('Goods receipt lines are append-only.'));
    }

    /** @return BelongsTo<GoodsReceipt, $this> */
    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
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
