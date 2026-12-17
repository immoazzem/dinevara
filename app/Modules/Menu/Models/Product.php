<?php

namespace App\Modules\Menu\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $name_en
 * @property string $name_bn
 * @property int $price_minor
 * @property bool $is_available
 * @property mixed $paused_until
 */
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected $fillable = [
        'tenant_id', 'category_id', 'name_en', 'name_bn', 'description_en', 'description_bn',
        'price_minor', 'cost_price_minor', 'prep_minutes', 'station', 'spice_level',
        'dietary_tags', 'allergens', 'allergens_verified', 'is_available', 'paused_until', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'cost_price_minor' => 'integer',
            'dietary_tags' => 'array',
            'allergens' => 'array',
            'allergens_verified' => 'boolean',
            'is_available' => 'boolean',
            'paused_until' => 'datetime',
        ];
    }

    protected static function newFactory(): ProductFactory
    {
        return ProductFactory::new();
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return HasMany<BranchProduct, $this> */
    public function branchProducts(): HasMany
    {
        return $this->hasMany(BranchProduct::class);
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

    /** Effective price at a branch: branch override wins over base price. */
    public function priceForBranch(Branch $branch): int
    {
        $override = $this->branchProducts
            ->firstWhere('branch_id', $branch->id)
            ?->price_override_minor;

        return $override ?? $this->price_minor;
    }

    /** 86 / pause / branch availability all close the product for ordering. */
    public function isOrderableAt(Branch $branch): bool
    {
        if (! $this->is_available || ($this->paused_until && $this->paused_until->isFuture())) {
            return false;
        }

        $branchProduct = $this->branchProducts->firstWhere('branch_id', $branch->id);

        return $branchProduct === null || $branchProduct->is_available;
    }
}
