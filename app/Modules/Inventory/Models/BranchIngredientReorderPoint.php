<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reorder point for one ingredient at one branch (plan 4.3),
 * in canonical milli-units.
 *
 * @property int $branch_id
 * @property int $ingredient_id
 * @property int $reorder_point_milli
 */
class BranchIngredientReorderPoint extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'branch_id', 'ingredient_id', 'reorder_point_milli'];

    protected function casts(): array
    {
        return ['reorder_point_milli' => 'integer'];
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
