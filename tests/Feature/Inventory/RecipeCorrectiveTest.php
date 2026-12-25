<?php

use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Models\ModifierRecipeEffect;
use App\Modules\Inventory\Models\Recipe;
use App\Modules\Inventory\Models\RecipeVersionLine;
use App\Modules\Inventory\UnitConverter;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\ModifierGroup;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function publishedRecipeWorld(): array
{
    [, $branch, $product, $manager] = recipeWorld();
    $actions = app(RecipeActions::class);
    $rice = $actions->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $egg = $actions->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $recipe = $actions->createRecipe($manager, $product);
    $v1 = $actions->publish($manager, $actions->createDraft($manager, $recipe, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 180_000],
    ]));

    return [$branch, $product, $manager, $actions, $rice, $egg, $recipe, $v1];
}

/** Expect a database-level failure without poisoning the PG test transaction (savepoint rollback). */
function failsAtDatabase(callable $work): void
{
    expect(fn () => DB::transaction($work))->toThrow(Exception::class);
}

test('named variant recipes are explicitly rejected in this slice', function () {
    [, , $product, $manager] = recipeWorld();
    $actions = app(RecipeActions::class);

    expect(fn () => $actions->createRecipe($manager, $product, 'large'))
        ->toThrow(ValidationException::class);
    expect(Recipe::query()->count())->toBe(0);
});

test('database unique index rejects duplicate recipe rows bypassing the action', function () {
    [, , $product, $manager] = recipeWorld();
    app(RecipeActions::class)->createRecipe($manager, $product);

    failsAtDatabase(fn () => DB::table('recipes')->insert([
        'tenant_id' => $product->tenant_id, 'product_id' => $product->id, 'variant_key' => '',
        'created_at' => now(), 'updated_at' => now(),
    ]));
    expect(Recipe::query()->count())->toBe(1);
});

test('published and superseded children are immutable via model, bulk and reparent paths', function () {
    [, , $manager, $actions, $rice, $egg, $recipe, $v1] = publishedRecipeWorld();
    $draft = $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 1]]);
    $line = $v1->lines->first();

    // Insert into published version (model + bulk).
    failsAtDatabase(fn () => RecipeVersionLine::create(['tenant_id' => $v1->tenant_id, 'recipe_version_id' => $v1->id, 'ingredient_id' => $egg->id, 'quantity_milli' => 1]));
    failsAtDatabase(fn () => DB::table('recipe_version_lines')->insert(['tenant_id' => $v1->tenant_id, 'recipe_version_id' => $v1->id, 'ingredient_id' => $egg->id, 'quantity_milli' => 1, 'created_at' => now(), 'updated_at' => now()]));

    // Reparent published -> draft, draft -> published, bulk update/delete.
    failsAtDatabase(fn () => $line->update(['recipe_version_id' => $draft->id]));
    failsAtDatabase(fn () => $draft->lines->first()->update(['recipe_version_id' => $v1->id]));
    failsAtDatabase(fn () => DB::table('recipe_version_lines')->where('id', $line->id)->update(['quantity_milli' => 1]));
    failsAtDatabase(fn () => DB::table('recipe_version_lines')->where('id', $line->id)->update(['recipe_version_id' => $draft->id]));
    failsAtDatabase(fn () => DB::table('recipe_version_lines')->where('id', $line->id)->delete());
    failsAtDatabase(fn () => RecipeVersionLine::query()->where('id', $line->id)->update(['quantity_milli' => 1]));
    failsAtDatabase(fn () => RecipeVersionLine::query()->where('id', $line->id)->delete());

    // Modifier effects: same membership/content lock.
    $group = ModifierGroup::create(['tenant_id' => $v1->tenant_id, 'product_id' => $recipe->product_id, 'name_en' => 'Extras', 'name_bn' => 'x']);
    $modifier = Modifier::create(['tenant_id' => $v1->tenant_id, 'modifier_group_id' => $group->id, 'name_en' => 'Egg', 'name_bn' => 'x', 'price_delta_minor' => 100]);
    failsAtDatabase(fn () => ModifierRecipeEffect::create(['tenant_id' => $v1->tenant_id, 'recipe_version_id' => $v1->id, 'modifier_id' => $modifier->id, 'ingredient_id' => $egg->id, 'effect_type' => 'add', 'quantity_milli' => 1]));
    failsAtDatabase(fn () => DB::table('modifier_recipe_effects')->insert(['tenant_id' => $v1->tenant_id, 'recipe_version_id' => $v1->id, 'modifier_id' => $modifier->id, 'ingredient_id' => $egg->id, 'effect_type' => 'add', 'quantity_milli' => 1, 'created_at' => now(), 'updated_at' => now()]));

    // Supersede, then the same locks hold on the superseded version.
    $actions->publish($manager, $draft);
    expect($v1->fresh()->status)->toBe('superseded');
    failsAtDatabase(fn () => DB::table('recipe_version_lines')->where('id', $line->id)->update(['quantity_milli' => 2]));
    failsAtDatabase(fn () => DB::table('recipe_version_lines')->where('id', $line->id)->delete());
    expect($line->fresh()->quantity_milli)->toBe(180_000)
        ->and($line->fresh()->recipe_version_id)->toBe($v1->id);
});

test('pinned order composition survives publish and mutation attempts', function () {
    [$branch, $product, $manager, $actions, $rice, , $recipe, $v1] = publishedRecipeWorld();

    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $product->id, 'qty' => 1],
        ['product_id' => $product->id, 'qty' => 2],
    ], (string) Str::uuid());
    expect($order->items->pluck('recipe_version_id')->unique()->all())->toBe([$v1->id]);

    $v2 = $actions->publish($manager, $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 200_000]]));
    failsAtDatabase(fn () => DB::table('recipe_version_lines')->where('recipe_version_id', $v1->id)->update(['quantity_milli' => 1]));

    $pinned = $order->fresh()->items->first()->recipeVersion;
    expect($pinned->id)->toBe($v1->id)
        ->and($pinned->lines->first()->quantity_milli)->toBe(180_000)
        ->and($v2->lines->first()->quantity_milli)->toBe(200_000);
});

test('order snapshot resolution is one query for the whole order', function () {
    [$branch, $product, , , , , , $v1] = publishedRecipeWorld();
    $queries = 0;
    DB::listen(function ($query) use (&$queries) {
        if (str_contains($query->sql, 'recipe_versions')) {
            $queries++;
        }
    });

    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $product->id, 'qty' => 1],
        ['product_id' => $product->id, 'qty' => 1],
        ['product_id' => $product->id, 'qty' => 1],
    ], (string) Str::uuid());

    expect($queries)->toBe(1)
        ->and($order->items->pluck('recipe_version_id')->unique()->all())->toBe([$v1->id]);
});

test('modifier effects must apply to the recipe product or its category', function () {
    [$tenant, , $product, $manager] = recipeWorld();
    $actions = app(RecipeActions::class);
    $egg = $actions->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $recipe = $actions->createRecipe($manager, $product);

    $otherCategory = Category::factory()->create(['tenant_id' => $tenant->id]);
    $otherProduct = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $otherCategory->id, 'price_minor' => 1000]);
    $foreignGroup = ModifierGroup::create(['tenant_id' => $tenant->id, 'product_id' => $otherProduct->id, 'name_en' => 'Foreign', 'name_bn' => 'x']);
    $foreign = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $foreignGroup->id, 'name_en' => 'F', 'name_bn' => 'x', 'price_delta_minor' => 1]);

    expect(fn () => $actions->createDraft($manager, $recipe,
        [['ingredient_id' => $egg->id, 'quantity_milli' => 1000]],
        [['modifier_id' => $foreign->id, 'ingredient_id' => $egg->id, 'effect_type' => 'add', 'quantity_milli' => 1000]],
    ))->toThrow(ValidationException::class);

    // Category-scoped group (same scope MenuService prices) is allowed.
    $categoryGroup = ModifierGroup::create(['tenant_id' => $tenant->id, 'category_id' => $product->category_id, 'name_en' => 'Cat', 'name_bn' => 'x']);
    $categoryModifier = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $categoryGroup->id, 'name_en' => 'C', 'name_bn' => 'x', 'price_delta_minor' => 1]);
    $draft = $actions->createDraft($manager, $recipe,
        [['ingredient_id' => $egg->id, 'quantity_milli' => 1000]],
        [['modifier_id' => $categoryModifier->id, 'ingredient_id' => $egg->id, 'effect_type' => 'add', 'quantity_milli' => 1000]],
    );
    expect($draft->modifierEffects)->toHaveCount(1);

    // Clone to a product where the effect does not apply: rejected, not remapped.
    $target = $actions->createRecipe($manager, $otherProduct);
    expect(fn () => $actions->cloneVersion($manager, $draft, $target))->toThrow(ValidationException::class);
});

test('unit conversion overflow is checked exact arithmetic', function () {
    expect(fn () => UnitConverter::toCanonicalMilli('g', 'kg', PHP_INT_MAX))->toThrow(ValidationException::class)
        ->and(fn () => UnitConverter::toCanonicalMilli('pcs', 'dozen', intdiv(PHP_INT_MAX, 12) + 1))->toThrow(ValidationException::class)
        ->and(fn () => UnitConverter::toCanonicalMilli('g', 'pack', PHP_INT_MAX, 500_000))->toThrow(ValidationException::class)
        ->and(UnitConverter::toCanonicalMilli('g', 'kg', intdiv(PHP_INT_MAX, 1000)))->toBe(intdiv(PHP_INT_MAX, 1000) * 1000)
        // Pack fraction reduction: exact result without intermediate overflow.
        ->and(UnitConverter::toCanonicalMilli('g', 'pack', 1000, PHP_INT_MAX))->toBe(PHP_INT_MAX);
});
