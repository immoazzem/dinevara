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
            // Membership and content lock: both the original and
            // the target version must be drafts (reparenting a
            // published child out, or a draft child in, is barred).
            // The database trigger in migration 000026 enforces
            // the same rule for bulk writes bypassing Eloquent.
            $versionIds = array_unique(array_filter([
                $line->getOriginal('recipe_version_id'),
                $line->recipe_version_id,
            ]));
            $statuses = RecipeVersion::withoutTenantScope()->whereIn('id', $versionIds)->pluck('status');
            if ($statuses->contains(fn ($status) => $status !== 'draft')) {
                throw ValidationException::withMessages(['recipe_version' => 'Lines of a published recipe version are immutable.']);
            }
        };
        static::creating($guard);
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
