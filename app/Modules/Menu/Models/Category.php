<?php

namespace App\Modules\Menu\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $name_en
 * @property string $name_bn
 */
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected $fillable = ['tenant_id', 'name_en', 'name_bn', 'slug', 'sort_order', 'is_active', 'available_from', 'available_to'];

    protected static function newFactory(): CategoryFactory
    {
        return CategoryFactory::new();
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @return HasMany<ModifierGroup, $this> */
    public function modifierGroups(): HasMany
    {
        return $this->hasMany(ModifierGroup::class);
    }

    public function name(string $locale = 'bn'): string
    {
        return $locale === 'en' ? $this->name_en : $this->name_bn;
    }
}
