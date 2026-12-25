<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/** @property int $quantity_milli */
class RecipeVersionLine extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'recipe_version_id', 'ingredient_id', 'quantity_milli', 'wastage_bp', 'is_optional'];

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer', 'wastage_bp' => 'integer', 'is_optional' => 'boolean'];
    }

    protected static function booted(): void
    {
        $guard = function (RecipeVersionLine $line) {
            $status = RecipeVersion::withoutTenantScope()->whereKey($line->recipe_version_id)->value('status');
            if ($status !== null && $status !== 'draft') {
                throw ValidationException::withMessages(['recipe_version' => 'Lines of a published recipe version are immutable.']);
            }
        };
        static::updating($guard);
        static::deleting($guard);
    }

    /** @return BelongsTo<RecipeVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class, 'recipe_version_id');
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
