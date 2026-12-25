<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\RecipeVersion;
use App\Modules\Inventory\UnitConverter;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\ModifierGroup;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function recipeWorld(): array
{
    $tenant = Tenant::factory()->create();
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    app(TenantContext::class)->set($tenant);
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $product = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name_en' => 'Biryani', 'price_minor' => 28000]);
    $manager = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'manager']);
    $cashier = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'cashier']);

    return [$tenant, $branch, $product, $manager, $cashier];
}

test('unit conversion is exact integer milli arithmetic', function () {
    expect(UnitConverter::toCanonicalMilli('g', 'kg', 1500))->toBe(1_500_000)
        ->and(UnitConverter::toCanonicalMilli('ml', 'L', 250))->toBe(250_000)
        ->and(UnitConverter::toCanonicalMilli('pcs', 'dozen', 2000))->toBe(24_000)
        ->and(UnitConverter::toCanonicalMilli('g', 'g', 500))->toBe(500)
        ->and(UnitConverter::toCanonicalMilli('g', 'pack', 2000, 500_000))->toBe(1_000_000);

    expect(fn () => UnitConverter::toCanonicalMilli('g', 'cup', 1000))->toThrow(ValidationException::class)
        ->and(fn () => UnitConverter::toCanonicalMilli('g', 'L', 1000))->toThrow(ValidationException::class)
        ->and(fn () => UnitConverter::toCanonicalMilli('g', 'pack', 1, 333))->toThrow(ValidationException::class);
});

test('manager creates ingredient recipe draft and publishes; cashier is denied unchanged', function () {
    [, , $product, $manager, $cashier] = recipeWorld();
    $actions = app(RecipeActions::class);

    expect(fn () => $actions->createIngredient($cashier, ['name_en' => 'Rice', 'canonical_unit' => 'g']))
        ->toThrow(AuthorizationException::class);
    expect(Ingredient::query()->count())->toBe(0);

    $rice = $actions->createIngredient($manager, ['name_en' => 'Rice', 'name_bn' => 'চাল', 'canonical_unit' => 'g', 'display_units' => ['kg', 'g']]);
    $recipe = $actions->createRecipe($manager, $product);
    $draft = $actions->createDraft($manager, $recipe, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 180_000, 'wastage_bp' => 500],
    ]);

    expect($draft->status)->toBe('draft')->and($draft->version_no)->toBe(1);

    $published = $actions->publish($manager, $draft);
    expect($published->status)->toBe('published')
        ->and($published->published_by)->toBe($manager->id)
        ->and($published->published_at)->not->toBeNull()
        ->and($recipe->fresh()->current_version_id)->toBe($published->id);
});

test('published version is immutable and publishing a new draft supersedes it', function () {
    [, , $product, $manager] = recipeWorld();
    $actions = app(RecipeActions::class);
    $rice = $actions->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $recipe = $actions->createRecipe($manager, $product);
    $v1 = $actions->publish($manager, $actions->createDraft($manager, $recipe, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 180_000],
    ]));

    expect(fn () => $v1->update(['version_no' => 99]))->toThrow(ValidationException::class)
        ->and(fn () => $v1->delete())->toThrow(ValidationException::class)
        ->and(fn () => $v1->lines->first()->update(['quantity_milli' => 1]))->toThrow(ValidationException::class)
        ->and(fn () => $actions->updateDraft($manager, $v1, []))->toThrow(ValidationException::class);

    $v2 = $actions->publish($manager, $actions->createDraft($manager, $recipe, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 200_000],
    ]));

    expect($v1->fresh()->status)->toBe('superseded')
        ->and($v2->status)->toBe('published')
        ->and(RecipeVersion::query()->where('status', 'published')->count())->toBe(1)
        ->and($recipe->fresh()->current_version_id)->toBe($v2->id);
});

test('database allows exactly one published version per recipe', function () {
    [, , $product, $manager] = recipeWorld();
    $actions = app(RecipeActions::class);
    $rice = $actions->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $recipe = $actions->createRecipe($manager, $product);
    $actions->publish($manager, $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 1]]));
    $draft2 = $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 2]]);

    // Bypass the action: the partial unique index must still hold.
    expect(fn () => DB::table('recipe_versions')->where('id', $draft2->id)->update(['status' => 'published']))
        ->toThrow(Exception::class);
});

test('order item snapshots published recipe version and survives later edits; missing recipe is null', function () {
    [, $branch, $product, $manager] = recipeWorld();
    $actions = app(RecipeActions::class);
    $rice = $actions->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $recipe = $actions->createRecipe($manager, $product);
    $v1 = $actions->publish($manager, $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 180_000]]));

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $product->id, 'qty' => 1]], (string) Str::uuid());
    expect($order->items->first()->recipe_version_id)->toBe($v1->id);

    $v2 = $actions->publish($manager, $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 200_000]]));
    expect($order->fresh()->items->first()->recipe_version_id)->toBe($v1->id);

    $order2 = app(PlaceOrder::class)->execute($branch, [['product_id' => $product->id, 'qty' => 1]], (string) Str::uuid());
    expect($order2->items->first()->recipe_version_id)->toBe($v2->id);

    $noRecipe = Product::factory()->create(['tenant_id' => $product->tenant_id, 'category_id' => $product->category_id, 'price_minor' => 1000]);
    $order3 = app(PlaceOrder::class)->execute($branch, [['product_id' => $noRecipe->id, 'qty' => 1]], (string) Str::uuid());
    expect($order3->items->first()->recipe_version_id)->toBeNull();
});

test('modifier recipe effects are versioned with the recipe version', function () {
    [$tenant, , $product, $manager] = recipeWorld();
    $actions = app(RecipeActions::class);
    $egg = $actions->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $group = ModifierGroup::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'name_en' => 'Extras', 'name_bn' => 'অতিরিক্ত']);
    $extraEgg = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'Extra egg', 'name_bn' => 'ডিম', 'price_delta_minor' => 3000]);
    $recipe = $actions->createRecipe($manager, $product);

    $v1 = $actions->publish($manager, $actions->createDraft($manager, $recipe,
        [['ingredient_id' => $egg->id, 'quantity_milli' => 1000]],
        [['modifier_id' => $extraEgg->id, 'ingredient_id' => $egg->id, 'effect_type' => 'add', 'quantity_milli' => 1000]],
    ));

    expect($v1->modifierEffects)->toHaveCount(1)
        ->and($v1->modifierEffects->first()->quantity_milli)->toBe(1000)
        ->and(fn () => $v1->modifierEffects->first()->update(['quantity_milli' => 5]))->toThrow(ValidationException::class);
});

test('cross-tenant ingredients and products are rejected', function () {
    [, , $product, $manager] = recipeWorld();
    $actions = app(RecipeActions::class);
    $other = Tenant::factory()->create();
    $foreign = Ingredient::withoutTenantScope()->create(['tenant_id' => $other->id, 'name_en' => 'Foreign', 'canonical_unit' => 'g']);
    $recipe = $actions->createRecipe($manager, $product);

    expect(fn () => $actions->createDraft($manager, $recipe, [['ingredient_id' => $foreign->id, 'quantity_milli' => 1]]))
        ->toThrow(ValidationException::class);

    $foreignManager = TenantMembership::factory()->create(['tenant_id' => $other->id, 'role' => 'manager']);
    expect(fn () => $actions->createRecipe($foreignManager, $product))->toThrow(AuthorizationException::class);
});

test('recipe cloning creates an editable draft copy', function () {
    [, , $product, $manager] = recipeWorld();
    $actions = app(RecipeActions::class);
    $rice = $actions->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $recipe = $actions->createRecipe($manager, $product);
    $v1 = $actions->publish($manager, $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 180_000, 'wastage_bp' => 250]]));

    $clone = $actions->cloneVersion($manager, $v1);
    expect($clone->status)->toBe('draft')
        ->and($clone->version_no)->toBe(2)
        ->and($clone->lines->first()->quantity_milli)->toBe(180_000)
        ->and($clone->lines->first()->wastage_bp)->toBe(250);

    $actions->updateDraft($manager, $clone, [['ingredient_id' => $rice->id, 'quantity_milli' => 190_000]]);
    expect($clone->fresh()->lines->first()->quantity_milli)->toBe(190_000)
        ->and($v1->fresh()->lines->first()->quantity_milli)->toBe(180_000);
});

test('duplicate recipe for same product and variant is rejected', function () {
    [, , $product, $manager] = recipeWorld();
    $actions = app(RecipeActions::class);
    $actions->createRecipe($manager, $product);
    expect(fn () => $actions->createRecipe($manager, $product))->toThrow(ValidationException::class);
    // Named variants are deferred this slice: explicitly rejected.
    expect(fn () => $actions->createRecipe($manager, $product, 'large'))
        ->toThrow(ValidationException::class);
});
