<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\ModifierGroup;
use App\Modules\Menu\Models\Product;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Genuine PG races: publish vs child UPDATE/INSERT. The mutation
 * transaction holds its write open (pg_sleep) while publish runs.
 * Invariant: publish must not complete while a child mutation that
 * later succeeds is still uncommitted — the mutation is either
 * serialized before publication or rejected after it.
 */
beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
});

afterEach(function () {
    $tenantId = $GLOBALS['recipe_race_tenant_id'] ?? null;
    if (! $tenantId) {
        return;
    }
    DB::commit();
    // Teardown only: published/superseded children are immutable,
    // so cleanup must bypass the guard trigger.
    DB::statement("SET session_replication_role = 'replica'");
    foreach (['modifier_recipe_effects', 'recipe_version_lines', 'recipe_versions', 'recipes', 'ingredients', 'modifiers', 'modifier_groups', 'products', 'categories', 'branches', 'tenant_memberships'] as $table) {
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
            DB::table($table)->where('tenant_id', $tenantId)->delete();
        }
    }
    DB::table('tenants')->where('id', $tenantId)->delete();
    DB::statement("SET session_replication_role = 'origin'");
    $GLOBALS['recipe_race_tenant_id'] = null;
    DB::beginTransaction();
});

function recipeRaceWorld(): array
{
    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);
    $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $product = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name_en' => 'Race Biryani', 'price_minor' => 28000]);
    $manager = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'manager']);
    $actions = app(RecipeActions::class);
    $rice = $actions->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $egg = $actions->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $recipe = $actions->createRecipe($manager, $product);
    $group = ModifierGroup::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'name_en' => 'Extras', 'name_bn' => 'x']);
    $modifier = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'Egg', 'name_bn' => 'x', 'price_delta_minor' => 100]);
    $GLOBALS['recipe_race_tenant_id'] = $tenant->id;

    return [$tenant, $product, $manager, $actions, $rice, $egg, $recipe, $modifier];
}

/** Fork mutation (holds tx open) vs publish; return [mutationResult, publishDoneAt, mutationDoneAt]. */
function publishRace(callable $mutate, callable $publish): array
{
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-recipe-race-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $spawn = function (string $name, callable $work) use ($dir) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                DB::purge();
                DB::reconnect();
                $result = $work();
            } catch (Throwable $e) {
                $result = 'error:'.$e->getMessage();
            }
            file_put_contents("{$dir}/{$name}.txt", $result.'|'.microtime(true));
            posix_kill(posix_getpid(), SIGKILL);
        }

        return $pid;
    };
    $pids = [$spawn('mutate', $mutate)];
    usleep(300_000); // mutation write is in flight, tx uncommitted
    $pids[] = $spawn('publish', $publish);
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    DB::reconnect();
    DB::beginTransaction();
    $out = [];
    foreach (['mutate', 'publish'] as $name) {
        [$result, $at] = explode('|', (string) file_get_contents("{$dir}/{$name}.txt"));
        $out[$name] = [$result, (float) $at];
        @unlink("{$dir}/{$name}.txt");
    }
    @rmdir($dir);

    return $out;
}

function assertSerialized(array $race): void
{
    [$mutateResult, $mutateAt] = $race['mutate'];
    [$publishResult, $publishAt] = $race['publish'];
    expect($publishResult)->toBe('published');
    if ($mutateResult === 'mutated') {
        // Serialized before publication: publish finished after the
        // mutation committed, never while it was still in flight.
        expect($publishAt)->toBeGreaterThan($mutateAt);
    } else {
        expect($mutateResult)->toStartWith('error:');
    }
}

test('publish vs line update race serializes x3', function () {
    [, , $manager, $actions, $rice, , $recipe] = recipeRaceWorld();
    for ($i = 0; $i < 3; $i++) {
        $draft = $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 180_000]]);
        $lineId = $draft->lines->first()->id;
        $race = publishRace(
            fn () => DB::transaction(function () use ($lineId) {
                DB::table('recipe_version_lines')->where('id', $lineId)->update(['quantity_milli' => 1]);
                DB::statement('SELECT pg_sleep(0.8)');

                return 'mutated';
            }),
            function () use ($manager, $actions, $draft) {
                $actions->publish($manager, $draft->fresh());

                return 'published';
            },
        );
        assertSerialized($race);
        expect(DB::table('recipe_versions')->where('id', $draft->id)->value('status'))->toBe('published');
    }
});

test('publish vs line insert race serializes x3', function () {
    [$tenant, , $manager, $actions, $rice, $egg, $recipe] = recipeRaceWorld();
    for ($i = 0; $i < 3; $i++) {
        $draft = $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 180_000]]);
        $race = publishRace(
            fn () => DB::transaction(function () use ($tenant, $draft, $egg) {
                DB::table('recipe_version_lines')->insert(['tenant_id' => $tenant->id, 'recipe_version_id' => $draft->id, 'ingredient_id' => $egg->id, 'quantity_milli' => 1, 'created_at' => now(), 'updated_at' => now()]);
                DB::statement('SELECT pg_sleep(0.8)');

                return 'mutated';
            }),
            function () use ($manager, $actions, $draft) {
                $actions->publish($manager, $draft->fresh());

                return 'published';
            },
        );
        assertSerialized($race);
    }
});

test('publish vs modifier effect update race serializes x3', function () {
    [, , $manager, $actions, $rice, $egg, $recipe, $modifier] = recipeRaceWorld();
    for ($i = 0; $i < 3; $i++) {
        $draft = $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 180_000]], [
            ['modifier_id' => $modifier->id, 'ingredient_id' => $egg->id, 'effect_type' => 'add', 'quantity_milli' => 1000],
        ]);
        $effectId = $draft->modifierEffects->first()->id;
        $race = publishRace(
            fn () => DB::transaction(function () use ($effectId) {
                DB::table('modifier_recipe_effects')->where('id', $effectId)->update(['quantity_milli' => 1]);
                DB::statement('SELECT pg_sleep(0.8)');

                return 'mutated';
            }),
            function () use ($manager, $actions, $draft) {
                $actions->publish($manager, $draft->fresh());

                return 'published';
            },
        );
        assertSerialized($race);
    }
});
