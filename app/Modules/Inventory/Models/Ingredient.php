<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property string $canonical_unit */
class Ingredient extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'name_en', 'name_bn', 'canonical_unit', 'display_units', 'pack_size_milli', 'is_active'];

    protected function casts(): array
    {
        return ['display_units' => 'array', 'pack_size_milli' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return HasMany<RecipeVersionLine, $this> */
    public function recipeLines(): HasMany
    {
        return $this->hasMany(RecipeVersionLine::class);
    }
}
