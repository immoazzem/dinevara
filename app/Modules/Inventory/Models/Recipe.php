<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Menu\Models\Product;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property string|null $variant_key */
class Recipe extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'product_id', 'variant_key', 'current_version_id'];

    /** '' in storage is the default variant, exposed as null. */
    protected function variantKey(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === '' ? null : $value,
            set: fn (?string $value) => $value ?? '',
        );
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return HasMany<RecipeVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(RecipeVersion::class);
    }

    /** @return BelongsTo<RecipeVersion, $this> */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class, 'current_version_id');
    }
}
