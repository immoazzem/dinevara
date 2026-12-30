<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The FEFO split of one deduction across batches (plan 3.1).
 *
 * @property int $batch_id
 * @property int $quantity_milli
 * @property int|null $cost_paisa
 */
class StockAllocation extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'deduction_id', 'batch_id', 'ingredient_id', 'quantity_milli', 'cost_paisa',
    ];

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer', 'cost_paisa' => 'integer'];
    }

    /** @return BelongsTo<StockDeduction, $this> */
    public function deduction(): BelongsTo
    {
        return $this->belongsTo(StockDeduction::class, 'deduction_id');
    }

    /** @return BelongsTo<StockBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'batch_id');
    }
}
