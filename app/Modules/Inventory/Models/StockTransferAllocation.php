<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * FEFO allocation of one transfer line against one source
 * batch (plan 4.5), preserving that batch's individual unit
 * cost, expiry and allocated paisa value — never blended.
 * Null value/cost means unknown-cost provenance, never zero.
 * Receipt creates exactly one destination batch per
 * allocation (unique transfer_allocation_id on batches).
 *
 * @property int $stock_transfer_line_id
 * @property int $source_batch_id
 * @property int $quantity_milli
 * @property int|null $unit_cost_micro
 * @property int|null $allocated_value_paisa
 * @property Carbon|null $expiry_date
 * @property Carbon|null $expires_at
 * @property int|null $destination_batch_id
 */
class StockTransferAllocation extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'stock_transfer_line_id', 'source_batch_id',
        'quantity_milli', 'unit_cost_micro', 'allocated_value_paisa',
        'expiry_date', 'expires_at', 'destination_batch_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity_milli' => 'integer',
            'unit_cost_micro' => 'integer',
            'allocated_value_paisa' => 'integer',
            'expiry_date' => 'date:Y-m-d',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<StockTransferLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(StockTransferLine::class, 'stock_transfer_line_id');
    }

    /** @return BelongsTo<StockBatch, $this> */
    public function sourceBatch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'source_batch_id');
    }

    /** @return BelongsTo<StockBatch, $this> */
    public function destinationBatch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'destination_batch_id');
    }
}
