<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Stateful low-stock alert (plan 4.3): opens when available
 * stock crosses below the branch reorder point, closes when
 * it rises above it again — one alert per crossing, never a
 * repeat for the same crossing. Open/close are delivered via
 * the domain-event outbox.
 *
 * @property int $branch_id
 * @property int $ingredient_id
 * @property string $status
 * @property int $reorder_point_milli
 * @property int $opened_available_milli
 * @property Carbon $opened_at
 * @property int|null $closed_available_milli
 * @property Carbon|null $closed_at
 */
class StockAlert extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'ingredient_id', 'status',
        'reorder_point_milli', 'opened_available_milli', 'opened_at',
        'closed_available_milli', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'reorder_point_milli' => 'integer',
            'opened_available_milli' => 'integer',
            'opened_at' => 'datetime',
            'closed_available_milli' => 'integer',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
