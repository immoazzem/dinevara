<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * Append-only stock ledger entry (plan 3.1). Corrections are new
 * movements, never edits; a database trigger enforces the same
 * rule for bulk writes.
 *
 * @property string $type
 * @property int $quantity_milli signed
 * @property int|null $batch_id
 */
class StockMovement extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [
        'tenant_id', 'branch_id', 'ingredient_id', 'batch_id', 'deduction_id', 'type',
        'quantity_milli', 'cost_paisa', 'reference_type', 'reference_id',
        'actor_membership_id', 'business_date', 'reason', 'created_at',
        'movement_group_id', 'idempotency_key', 'payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'quantity_milli' => 'integer',
            'cost_paisa' => 'integer',
            'business_date' => 'date:Y-m-d',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        $guard = function () {
            throw ValidationException::withMessages([
                'movement' => 'Stock movements are append-only; post a correcting movement instead.',
            ]);
        };
        static::updating($guard);
        static::deleting($guard);
    }

    /** @return BelongsTo<StockBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'batch_id');
    }

    /** @return BelongsTo<StockDeduction, $this> */
    public function deduction(): BelongsTo
    {
        return $this->belongsTo(StockDeduction::class, 'deduction_id');
    }
}
