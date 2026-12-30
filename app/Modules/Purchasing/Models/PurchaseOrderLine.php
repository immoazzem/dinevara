<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * One ordered ingredient with its immutable unit-price
 * snapshot (plan 5.1). received_milli is cumulative accepted
 * stock; damaged_milli cumulative damaged deliveries.
 *
 * @property int $purchase_order_id
 * @property int $ingredient_id
 * @property int $ordered_milli
 * @property int $unit_price_micro
 * @property int $line_value_paisa
 * @property int $received_milli
 * @property int $damaged_milli
 */
class PurchaseOrderLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'purchase_order_id', 'ingredient_id', 'ordered_milli',
        'unit_price_micro', 'line_value_paisa', 'received_milli', 'damaged_milli', 'returned_milli',
    ];

    protected function casts(): array
    {
        return [
            'ordered_milli' => 'integer', 'unit_price_micro' => 'integer',
            'line_value_paisa' => 'integer', 'received_milli' => 'integer',
            'damaged_milli' => 'integer', 'returned_milli' => 'integer',
        ];
    }

    /**
     * The snapshot (tenant, order, ingredient, ordered
     * quantity, unit price, line value) is immutable from
     * creation and lines only join a draft order; only the
     * cumulative received/damaged/returned quantities move.
     * Database triggers in migration 000035 enforce the same
     * rule for bulk writes bypassing Eloquent.
     */
    protected static function booted(): void
    {
        static::creating(function (PurchaseOrderLine $line) {
            $status = PurchaseOrder::withoutTenantScope()
                ->whereKey($line->purchase_order_id)->value('status');
            if ($status !== 'draft') {
                throw new RuntimeException('Purchase order lines can only be added to a draft purchase order.');
            }
            $expected = bcdiv(bcadd(
                bcmul((string) $line->ordered_milli, (string) $line->unit_price_micro),
                '500000000',
            ), '1000000000', 0);
            if ($line->ordered_milli <= 0 || $line->unit_price_micro < 0
                || bccomp((string) $line->line_value_paisa, $expected) !== 0) {
                throw new RuntimeException('Purchase order line value must equal its immutable price snapshot.');
            }
        });
        static::updating(function (PurchaseOrderLine $line) {
            if ($line->isDirty([
                'tenant_id', 'purchase_order_id', 'ingredient_id',
                'ordered_milli', 'unit_price_micro', 'line_value_paisa',
            ])) {
                throw new RuntimeException('Purchase order line snapshots are immutable.');
            }
        });
        static::deleting(function (PurchaseOrderLine $line) {
            $parent = PurchaseOrder::withoutTenantScope()
                ->whereKey($line->purchase_order_id)->first(['status', 'ordered_at']);
            if ($parent !== null
                && (! in_array($parent->status, ['draft', 'cancelled'], true) || $parent->ordered_at !== null)) {
                throw new RuntimeException('Lines of an ordered purchase order cannot be deleted.');
            }
        });
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
