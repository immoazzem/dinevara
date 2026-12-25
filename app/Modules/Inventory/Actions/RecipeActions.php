<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\Recipe;
use App\Modules\Inventory\Models\RecipeVersion;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\Product;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase 3 P3-01a: ingredients and immutable recipe versions
 * (docs/PHASE-3-PLAN.md sections 1-2). Publishing requires
 * inventory.recipes.manage (owner/manager, plan 10.4).
 */
class RecipeActions
{
    private function authorize(TenantMembership $actor, int $tenantId): void
    {
        if ($actor->tenant_id !== $tenantId || ! RolePermissions::allows($actor, 'inventory.recipes.manage')) {
            throw new AuthorizationException('You cannot manage recipes for this restaurant.');
        }
    }

    /** @param array{name_en: string, name_bn?: string|null, canonical_unit: string, display_units?: array<int, string>|null, pack_size_milli?: int|null} $attrs */
    public function createIngredient(TenantMembership $actor, array $attrs): Ingredient
    {
        $this->authorize($actor, $actor->tenant_id);

        if (! in_array($attrs['canonical_unit'], ['g', 'ml', 'pcs'], true)) {
            throw ValidationException::withMessages(['canonical_unit' => 'Canonical unit must be g, ml or pcs.']);
        }

        return Ingredient::create([
            'tenant_id' => $actor->tenant_id,
            'name_en' => $attrs['name_en'],
            'name_bn' => $attrs['name_bn'] ?? null,
            'canonical_unit' => $attrs['canonical_unit'],
            'display_units' => $attrs['display_units'] ?? null,
            'pack_size_milli' => $attrs['pack_size_milli'] ?? null,
            'is_active' => true,
        ]);
    }

    public function createRecipe(TenantMembership $actor, Product $product, ?string $variantKey = null): Recipe
    {
        $this->authorize($actor, $product->tenant_id);

        // Named-variant recipes are explicitly deferred in this
        // slice: order lines carry no variant selection yet, so a
        // named recipe could never be snapshotted. Reject rather
        // than silently store an unreachable recipe.
        if ($variantKey !== null && $variantKey !== '') {
            throw ValidationException::withMessages(['recipe' => 'Named-variant recipes are not supported yet; create the default recipe for this product.']);
        }

        try {
            // Nested transaction = savepoint on PostgreSQL, so a
            // unique-violation rollback leaves the caller's
            // transaction usable for the conflict check below.
            return DB::transaction(fn () => Recipe::create([
                'tenant_id' => $product->tenant_id,
                'product_id' => $product->id,
                'variant_key' => '',
            ]));
        } catch (QueryException $e) {
            // Unique (tenant, product, variant) won a concurrent
            // create race: surface the same domain error as a
            // sequential duplicate, never a raw SQL failure.
            if (Recipe::withoutTenantScope()
                ->where('tenant_id', $product->tenant_id)
                ->where('product_id', $product->id)
                ->where('variant_key', '')
                ->exists()) {
                throw ValidationException::withMessages(['recipe' => 'This product already has a recipe for that variant.']);
            }
            throw $e;
        }
    }

    /**
     * @param  array<int, array{ingredient_id: int, quantity_milli: int, wastage_bp?: int, is_optional?: bool}>  $lines
     * @param  array<int, array{modifier_id: int, ingredient_id: int, effect_type: string, quantity_milli: int}>  $effects
     */
    public function createDraft(TenantMembership $actor, Recipe $recipe, array $lines, array $effects = []): RecipeVersion
    {
        $this->authorize($actor, $recipe->tenant_id);
        $this->validateLines($recipe, $lines, $effects);

        return DB::transaction(function () use ($recipe, $lines, $effects) {
            $locked = Recipe::withoutTenantScope()->lockForUpdate()->findOrFail($recipe->id);
            $version = RecipeVersion::create([
                'tenant_id' => $locked->tenant_id,
                'recipe_id' => $locked->id,
                'version_no' => (int) $locked->versions()->max('version_no') + 1,
                'status' => 'draft',
            ]);
            $this->writeLines($version, $lines, $effects);

            return $version->fresh(['lines', 'modifierEffects']);
        });
    }

    /**
     * @param  array<int, array{ingredient_id: int, quantity_milli: int, wastage_bp?: int, is_optional?: bool}>  $lines
     * @param  array<int, array{modifier_id: int, ingredient_id: int, effect_type: string, quantity_milli: int}>  $effects
     */
    public function updateDraft(TenantMembership $actor, RecipeVersion $version, array $lines, array $effects = []): RecipeVersion
    {
        $this->authorize($actor, $version->tenant_id);
        if ($version->status !== 'draft') {
            throw ValidationException::withMessages(['recipe_version' => 'Only a draft version can be edited.']);
        }
        $this->validateLines($version->recipe, $lines, $effects);

        return DB::transaction(function () use ($version, $lines, $effects) {
            $locked = RecipeVersion::withoutTenantScope()->lockForUpdate()->findOrFail($version->id);
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['recipe_version' => 'Only a draft version can be edited.']);
            }
            $locked->lines()->delete();
            $locked->modifierEffects()->delete();
            $this->writeLines($locked, $lines, $effects);

            return $locked->fresh(['lines', 'modifierEffects']);
        });
    }

    public function publish(TenantMembership $actor, RecipeVersion $version): RecipeVersion
    {
        $this->authorize($actor, $version->tenant_id);

        return DB::transaction(function () use ($actor, $version) {
            $recipe = Recipe::withoutTenantScope()->lockForUpdate()->findOrFail($version->recipe_id);
            $locked = RecipeVersion::withoutTenantScope()->lockForUpdate()->findOrFail($version->id);
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['recipe_version' => 'Only a draft version can be published.']);
            }
            if ($locked->lines()->count() === 0) {
                throw ValidationException::withMessages(['recipe_version' => 'A recipe version needs at least one ingredient line.']);
            }

            RecipeVersion::withoutTenantScope()
                ->where('recipe_id', $recipe->id)
                ->where('status', 'published')
                ->lockForUpdate()
                ->get()
                ->each(fn (RecipeVersion $old) => $old->update(['status' => 'superseded']));

            $locked->update([
                'status' => 'published',
                'published_by' => $actor->id,
                'published_at' => now(),
                // No reference costs exist until P3-02/03 batches;
                // null marks theoretical cost incomplete (plan 2.2),
                // never zero.
                'theoretical_cost_micro' => null,
            ]);
            $recipe->update(['current_version_id' => $locked->id]);

            return $locked->fresh(['lines', 'modifierEffects']);
        });
    }

    /** Recipe cloning (plan 11.9): editable draft copy of any version. */
    public function cloneVersion(TenantMembership $actor, RecipeVersion $source, ?Recipe $target = null): RecipeVersion
    {
        $target ??= $source->recipe;
        $this->authorize($actor, $target->tenant_id);
        if ($source->tenant_id !== $target->tenant_id) {
            throw ValidationException::withMessages(['recipe_version' => 'Cannot clone a recipe from another restaurant.']);
        }

        $lines = $source->lines->map(fn ($line) => [
            'ingredient_id' => $line->ingredient_id,
            'quantity_milli' => $line->quantity_milli,
            'wastage_bp' => $line->wastage_bp,
            'is_optional' => $line->is_optional,
        ])->all();
        $effects = $source->modifierEffects->map(fn ($effect) => [
            'modifier_id' => $effect->modifier_id,
            'ingredient_id' => $effect->ingredient_id,
            'effect_type' => $effect->effect_type,
            'quantity_milli' => $effect->quantity_milli,
        ])->all();

        return $this->createDraft($actor, $target, $lines, $effects);
    }

    /**
     * Published version ids for many products in ONE query, so a
     * whole order snapshots one consistent composition even if a
     * publish commits while the order is being placed (a single
     * statement reads one snapshot). Missing recipe => absent key.
     *
     * @param  array<int>  $productIds
     * @return array<int, int> product_id => recipe_version_id
     */
    public static function publishedVersionIdsFor(int $tenantId, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return RecipeVersion::withoutTenantScope()
            ->join('recipes', 'recipes.id', '=', 'recipe_versions.recipe_id')
            ->where('recipes.tenant_id', $tenantId)
            ->whereIn('recipes.product_id', array_unique($productIds))
            ->where('recipes.variant_key', '')
            ->where('recipe_versions.status', 'published')
            ->pluck('recipe_versions.id', 'recipes.product_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, array<string, mixed>>  $effects
     */
    private function validateLines(Recipe $recipe, array $lines, array $effects): void
    {
        $tenantId = $recipe->tenant_id;
        $ingredientIds = collect($lines)->pluck('ingredient_id')
            ->merge(collect($effects)->pluck('ingredient_id'))->unique();
        $found = Ingredient::withoutTenantScope()
            ->where('tenant_id', $tenantId)->whereIn('id', $ingredientIds)->count();
        if ($found !== $ingredientIds->count()) {
            throw ValidationException::withMessages(['lines' => 'Every ingredient must belong to this restaurant.']);
        }

        foreach ($lines as $line) {
            if ((int) $line['quantity_milli'] <= 0 || (int) ($line['wastage_bp'] ?? 0) < 0 || (int) ($line['wastage_bp'] ?? 0) > 10000) {
                throw ValidationException::withMessages(['lines' => 'Line quantities must be positive and wastage within 0-100%.']);
            }
        }

        $modifierIds = collect($effects)->pluck('modifier_id')->unique();
        if ($modifierIds->isNotEmpty()) {
            // Same applicability scope MenuService prices: the
            // modifier's group must belong to this recipe's product
            // or to that product's category. Anything else can
            // never be selected on this product, so its effect
            // would be dead (or wrong after a clone) — reject,
            // including clones to an incompatible product.
            $categoryId = Product::withoutTenantScope()->whereKey($recipe->product_id)->value('category_id');
            $applicable = Modifier::withoutTenantScope()
                ->join('modifier_groups', 'modifier_groups.id', '=', 'modifiers.modifier_group_id')
                ->where('modifiers.tenant_id', $tenantId)
                ->whereIn('modifiers.id', $modifierIds)
                ->where(function ($q) use ($recipe, $categoryId) {
                    $q->where('modifier_groups.product_id', $recipe->product_id)
                        ->orWhere('modifier_groups.category_id', $categoryId);
                })
                ->count();
            if ($applicable !== $modifierIds->count()) {
                throw ValidationException::withMessages(['effects' => 'Every modifier must apply to this product or its category.']);
            }
        }
        foreach ($effects as $effect) {
            if (! in_array($effect['effect_type'], ['add', 'remove'], true) || (int) $effect['quantity_milli'] <= 0) {
                throw ValidationException::withMessages(['effects' => 'Modifier effects need add/remove and a positive quantity.']);
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, array<string, mixed>>  $effects
     */
    private function writeLines(RecipeVersion $version, array $lines, array $effects): void
    {
        foreach ($lines as $line) {
            $version->lines()->create([
                'tenant_id' => $version->tenant_id,
                'ingredient_id' => (int) $line['ingredient_id'],
                'quantity_milli' => (int) $line['quantity_milli'],
                'wastage_bp' => (int) ($line['wastage_bp'] ?? 0),
                'is_optional' => (bool) ($line['is_optional'] ?? false),
            ]);
        }
        foreach ($effects as $effect) {
            $version->modifierEffects()->create([
                'tenant_id' => $version->tenant_id,
                'modifier_id' => (int) $effect['modifier_id'],
                'ingredient_id' => (int) $effect['ingredient_id'],
                'effect_type' => $effect['effect_type'],
                'quantity_milli' => (int) $effect['quantity_milli'],
            ]);
        }
    }
}
