<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Menu\Models\Modifier;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/** @property int $quantity_milli */
class ModifierRecipeEffect extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'recipe_version_id', 'modifier_id', 'ingredient_id', 'effect_type', 'quantity_milli'];

    protected function casts(): array
    {
        return ['quantity_milli' => 'integer'];
    }

    protected static function booted(): void
    {
        $guard = function (ModifierRecipeEffect $effect) {
            // Membership and content lock: both the original and
            // the target version must be drafts (reparenting a
            // published child out, or a draft child in, is barred).
            // The database trigger in migration 000026 enforces
            // the same rule for bulk writes bypassing Eloquent.
            $versionIds = array_unique(array_filter([
                $effect->getOriginal('recipe_version_id'),
                $effect->recipe_version_id,
            ]));
            $statuses = RecipeVersion::withoutTenantScope()->whereIn('id', $versionIds)->pluck('status');
            if ($statuses->contains(fn ($status) => $status !== 'draft')) {
                throw ValidationException::withMessages(['recipe_version' => 'Modifier effects of a published recipe version are immutable.']);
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

    /** @return BelongsTo<Modifier, $this> */
    public function modifier(): BelongsTo
    {
        return $this->belongsTo(Modifier::class);
    }

    /** @return BelongsTo<Ingredient, $this> */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
