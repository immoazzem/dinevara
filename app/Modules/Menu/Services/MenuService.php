<?php

namespace App\Modules\Menu\Services;

use App\Modules\Floor\Models\Branch;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\ModifierGroup;
use App\Modules\Menu\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Server-authoritative menu pricing: clients submit product/modifier IDs
 * and quantities only; every price is resolved here from the database.
 */
class MenuService
{
    /** Active categories with orderable products for a branch. */
    public function menuForBranch(Branch $branch): Collection
    {
        return Category::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->with(['products' => fn ($q) => $q->orderBy('sort_order')->with('branchProducts', 'modifierGroups.modifiers')])
            ->get()
            ->map(function (Category $category) use ($branch) {
                $category->setRelation('products', $category->products
                    ->filter(fn (Product $p) => $p->isOrderableAt($branch))
                    ->values());

                return $category;
            })
            ->filter(fn (Category $c) => $c->products->isNotEmpty())
            ->values();
    }

    /**
     * Price one cart line: (branch unit price + modifier deltas) x qty.
     * Validates modifier group rules (required, min/max, availability).
     *
     * @param  array<int>  $modifierIds
     * @return array{product: Product, modifiers: Collection, unit_price_minor: int, line_total_minor: int}
     */
    public function priceLine(Branch $branch, int $productId, int $qty, array $modifierIds = []): array
    {
        if ($qty < 1) {
            throw ValidationException::withMessages(['qty' => 'Quantity must be at least 1.']);
        }

        $product = Product::query()->with(['branchProducts', 'modifierGroups.modifiers', 'category.modifierGroups.modifiers'])
            ->findOrFail($productId);

        if (! $product->isOrderableAt($branch)) {
            throw ValidationException::withMessages(['product_id' => "Product {$product->name_en} is not available at this branch."]);
        }

        /** @var Collection<int, ModifierGroup> $groups */
        $groups = $product->modifierGroups->merge($product->category->modifierGroups)->unique('id');
        $selected = Modifier::query()->whereIn('id', $modifierIds)->get();

        if ($selected->count() !== count(array_unique($modifierIds))) {
            throw ValidationException::withMessages(['modifiers' => 'Unknown modifier selected.']);
        }

        foreach ($groups as $group) {
            $chosen = $selected->where('modifier_group_id', $group->id);
            if ($group->is_required && $chosen->count() < max(1, $group->min_select)) {
                throw ValidationException::withMessages(['modifiers' => "Modifier group {$group->name_en} requires a selection."]);
            }
            if ($chosen->count() > $group->max_select) {
                throw ValidationException::withMessages(['modifiers' => "Modifier group {$group->name_en} allows at most {$group->max_select} selections."]);
            }
            foreach ($chosen as $modifier) {
                if (! $modifier->is_available) {
                    throw ValidationException::withMessages(['modifiers' => "Modifier {$modifier->name_en} is unavailable."]);
                }
            }
        }

        $stray = $selected->reject(fn (Modifier $m) => $groups->contains('id', $m->modifier_group_id));
        if ($stray->isNotEmpty()) {
            throw ValidationException::withMessages(['modifiers' => 'A selected modifier does not belong to this product.']);
        }

        $unit = $product->priceForBranch($branch) + (int) $selected->sum('price_delta_minor');

        return [
            'product' => $product,
            'modifiers' => $selected,
            'unit_price_minor' => $unit,
            'line_total_minor' => $unit * $qty,
        ];
    }
}
