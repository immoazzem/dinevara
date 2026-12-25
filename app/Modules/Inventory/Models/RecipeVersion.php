<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * Immutable once published (plan 2.2): the only permitted writes are
 * the draft -> published and published -> superseded transitions,
 * performed by RecipeActions inside a transaction.
 *
 * @property string $status
 * @property int $version_no
 */
class RecipeVersion extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'recipe_id', 'version_no', 'status', 'published_by', 'published_at', 'theoretical_cost_micro'];

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'published_at' => 'datetime', 'theoretical_cost_micro' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (RecipeVersion $version) {
            $original = $version->getOriginal('status');
            if ($original === 'draft') {
                return;
            }
            $allowed = ($original === 'published' && $version->status === 'superseded'
                && array_diff(array_keys($version->getDirty()), ['status', 'updated_at']) === []);
            if (! $allowed) {
                throw ValidationException::withMessages(['recipe_version' => 'A published recipe version is immutable. Create a new draft instead.']);
            }
        });

        static::deleting(function (RecipeVersion $version) {
            if ($version->status !== 'draft') {
                throw ValidationException::withMessages(['recipe_version' => 'A published recipe version cannot be deleted.']);
            }
        });
    }

    /** @return BelongsTo<Recipe, $this> */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    /** @return HasMany<RecipeVersionLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(RecipeVersionLine::class);
    }

    /** @return HasMany<ModifierRecipeEffect, $this> */
    public function modifierEffects(): HasMany
    {
        return $this->hasMany(ModifierRecipeEffect::class);
    }
}
