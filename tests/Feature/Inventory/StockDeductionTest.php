<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Actions\StockActions;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\Recipe;
use App\Modules\Inventory\Models\StockAllocation;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockDeduction;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockShortage;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\ModifierGroup;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\OrderActions;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @return array<int, mixed> [tenant, branch, product, manager, cashier] */
function stockWorld(): array
{
    $tenant = Tenant::factory()->create();
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    app(TenantContext::class)->set($tenant);
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $product = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name_en' => 'Biryani', 'price_minor' => 28000, 'station' => 'kitchen']);
    $manager = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'manager']);
    $cashier = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'cashier']);

    return [$tenant, $branch, $product, $manager, $cashier];
}

/** Publish a recipe for $product from lines/effects; returns version. */
function stockRecipe($manager, $product, array $lines, array $effects = [])
{
    $actions = app(RecipeActions::class);
    $recipe = Recipe::query()->where('product_id', $product->id)->first() ?? $actions->createRecipe($manager, $product);

    return $actions->publish($manager, $actions->createDraft($manager, $recipe, $lines, $effects));
}

/** Place a one-line order, ready it, serve it; returns the order. */
function stockServe($branch, $product, int $qty = 1, array $modifiers = [])
{
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $product->id, 'qty' => $qty, 'modifiers' => $modifiers],
    ], (string) Str::uuid());
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->readyItem($ticketItem);
    app(KitchenActions::class)->serveItem($ticketItem->fresh());

    return $order->fresh();
}

function stockReceive($manager, $branch, $ingredient, int $qtyMilli, int $valuePaisa, array $extra = []): StockBatch
{
    return app(StockActions::class)->receiveBatch($manager, $branch, $ingredient, array_merge([
        'quantity_milli' => $qtyMilli,
        'batch_value_paisa' => $valuePaisa,
        'source_type' => 'opening',
        'idempotency_key' => 'receipt:'.Str::uuid(),
    ], $extra));
}

test('manager records an opening batch with a receipt movement; cashier and kitchen are denied unchanged', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $kitchen = TenantMembership::factory()->create(['tenant_id' => $manager->tenant_id, 'role' => 'kitchen']);

    // Creating valued stock is a purchasing receipt, not waste
    // recording: inventory.movements.record (cashier/kitchen)
    // must not be able to mint stock.
    foreach ([$cashier, $kitchen] as $actor) {
        expect(fn () => stockReceive($actor, $branch, $rice, 10_000_000, 450_000))
            ->toThrow(AuthorizationException::class);
    }
    expect(StockBatch::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);

    // Frozen so the fixed expiry date cannot rot into the past.
    Carbon::setTestNow(Carbon::parse('2026-12-29 12:00:00', 'UTC'));
    try {
        $batch = stockReceive($manager, $branch, $rice, 10_000_000, 450_000, ['expiry_date' => '2027-01-10']);
    } finally {
        Carbon::setTestNow();
    }

    expect($batch->remaining_milli)->toBe(10_000_000)
        ->and($batch->batch_value_paisa)->toBe(450_000)
        ->and($batch->allocated_value_paisa)->toBe(0)
        // ৳4,500 for 10 kg = 45 paisa/g = 45,000,000 micro-paisa/g.
        ->and($batch->unit_cost_micro)->toBe(45_000_000)
        ->and($batch->status)->toBe('active');

    $movement = StockMovement::query()->sole();
    expect($movement->type)->toBe('receipt')
        ->and($movement->quantity_milli)->toBe(10_000_000)
        ->and($movement->cost_paisa)->toBe(450_000)
        ->and($movement->batch_id)->toBe($batch->id)
        ->and($movement->actor_membership_id)->toBe($manager->id);
});

test('batch receipt is idempotent per key and rejects a different payload under the same key', function () {
    [, $branch, , $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);

    $first = stockReceive($manager, $branch, $rice, 1_000_000, 45_000, ['idempotency_key' => 'opening-1']);
    $retry = stockReceive($manager, $branch, $rice, 1_000_000, 45_000, ['idempotency_key' => 'opening-1']);

    expect($retry->id)->toBe($first->id)
        ->and(StockBatch::query()->count())->toBe(1)
        ->and(StockMovement::query()->count())->toBe(1);

    expect(fn () => stockReceive($manager, $branch, $rice, 2_000_000, 45_000, ['idempotency_key' => 'opening-1']))
        ->toThrow(ValidationException::class);
    expect(StockBatch::query()->count())->toBe(1);
});

test('receipt rejects cross-tenant ingredient, other-branch assignment and invalid quantities', function () {
    [$tenant, $branch, , $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $other = Tenant::factory()->create();
    $foreign = Ingredient::withoutTenantScope()->create(['tenant_id' => $other->id, 'name_en' => 'Foreign', 'canonical_unit' => 'g']);
    $otherBranch = $tenant->branches()->create(['name' => 'Banani', 'slug' => 'banani', 'is_active' => true]);
    $pinned = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'manager', 'branch_id' => $otherBranch->id]);

    expect(fn () => stockReceive($manager, $branch, $foreign, 1000, 100))->toThrow(ValidationException::class)
        ->and(fn () => stockReceive($pinned, $branch, $rice, 1000, 100))->toThrow(AuthorizationException::class)
        ->and(fn () => stockReceive($manager, $branch, $rice, 0, 100))->toThrow(ValidationException::class)
        ->and(fn () => stockReceive($manager, $branch, $rice, 1000, -1))->toThrow(ValidationException::class);
    expect(StockBatch::query()->count())->toBe(0);
});

test('fixture A cumulative proportional rounding through real serves', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $batch = stockReceive($manager, $branch, $rice, 10_000_000, 450_000);

    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 333_000]]);
    stockServe($branch, $product);
    stockServe($branch, $product);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 9_334_000]]);
    stockServe($branch, $product);

    expect(StockAllocation::query()->orderBy('id')->pluck('cost_paisa')->all())
        ->toBe([14_985, 14_985, 420_030])
        ->and($batch->fresh()->remaining_milli)->toBe(0)
        ->and($batch->fresh()->allocated_value_paisa)->toBe(450_000)
        ->and($batch->fresh()->status)->toBe('depleted')
        ->and(StockDeduction::query()->where('status', 'posted')->count())->toBe(3);
});

test('fixture B rounding drift avoided', function () {
    [, $branch, $product, $manager] = stockWorld();
    $vial = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Saffron vial', 'canonical_unit' => 'pcs']);
    stockReceive($manager, $branch, $vial, 3_000, 10_000);
    stockRecipe($manager, $product, [['ingredient_id' => $vial->id, 'quantity_milli' => 1_000]]);

    stockServe($branch, $product);
    stockServe($branch, $product);
    stockServe($branch, $product);

    expect(StockAllocation::query()->orderBy('id')->pluck('cost_paisa')->all())
        ->toBe([3_333, 3_334, 3_333]);
});

test('FEFO is deterministic, null expiry last, expired batches excluded', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $today = Carbon::now('Asia/Dhaka')->toDateString();
    $tomorrow = Carbon::now('Asia/Dhaka')->addDay()->toDateString();
    $nextWeek = Carbon::now('Asia/Dhaka')->addWeek()->toDateString();
    $yesterday = Carbon::now('Asia/Dhaka')->subDay()->toDateString();

    $noExpiry = stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    $later = stockReceive($manager, $branch, $rice, 1_000_000, 20_000, ['expiry_date' => $nextWeek]);
    $expired = StockBatch::create([
        'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
        'received_at' => now()->subDays(5), 'expiry_date' => $yesterday,
        'quantity_milli' => 5_000_000, 'remaining_milli' => 5_000_000,
        'unit_cost_micro' => 1, 'batch_value_paisa' => 1, 'status' => 'active', 'source_type' => 'opening',
    ]);
    $soonest = stockReceive($manager, $branch, $rice, 1_000_000, 30_000, ['expiry_date' => $tomorrow]);
    $expiresToday = stockReceive($manager, $branch, $rice, 500_000, 15_000, ['expiry_date' => $today]);

    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 2_600_000]]);
    stockServe($branch, $product);

    $allocations = StockAllocation::query()->orderBy('id')->get();
    expect($allocations->pluck('batch_id')->all())
        ->toBe([$expiresToday->id, $soonest->id, $later->id, $noExpiry->id])
        ->and($allocations->pluck('quantity_milli')->all())->toBe([500_000, 1_000_000, 1_000_000, 100_000])
        ->and($expired->fresh()->remaining_milli)->toBe(5_000_000)
        ->and(StockShortage::query()->count())->toBe(0);
});

test('expiry uses the branch-local calendar date, not UTC or the business-day cutoff', function () {
    [, $branch, $product, $manager] = stockWorld();
    $branch->forceFill(['timezone' => 'Asia/Dhaka'])->save();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);

    // 20:00 UTC on the 29th is already 02:00 on the 30th in Dhaka:
    // a batch expiring 2026-12-29 is expired at the branch even
    // though the UTC date is still the 29th.
    Carbon::setTestNow(Carbon::parse('2026-12-29 20:00:00', 'UTC'));
    try {
        $stale = StockBatch::create([
            'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
            'received_at' => now()->subDays(5), 'expiry_date' => '2026-12-29',
            'quantity_milli' => 5_000_000, 'remaining_milli' => 5_000_000,
            'unit_cost_micro' => 1, 'batch_value_paisa' => 1, 'status' => 'active', 'source_type' => 'opening',
        ]);
        $fresh = stockReceive($manager, $branch, $rice, 1_000_000, 10_000, ['expiry_date' => '2026-12-30']);
        stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 400_000]]);
        stockServe($branch, $product);

        expect(StockAllocation::query()->sole()->batch_id)->toBe($fresh->id)
            ->and($stale->fresh()->remaining_milli)->toBe(5_000_000);
    } finally {
        Carbon::setTestNow();
    }
});

test('shortage records the uncovered part and allocates the covered part', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $batch = stockReceive($manager, $branch, $rice, 400_000, 4_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 1_000_000]]);

    $order = stockServe($branch, $product);

    $deduction = StockDeduction::query()->sole();
    expect($order->fulfilment_status)->toBe('served')
        ->and($deduction->status)->toBe('shortage')
        ->and($deduction->total_cost_paisa)->toBe(4_000)
        ->and($batch->fresh()->remaining_milli)->toBe(0);

    $shortage = StockShortage::query()->sole();
    expect($shortage->ingredient_id)->toBe($rice->id)
        ->and($shortage->quantity_milli)->toBe(600_000)
        ->and($shortage->status)->toBe('unresolved');

    $movement = StockMovement::query()->where('type', 'shortage')->sole();
    expect($movement->quantity_milli)->toBe(-600_000)
        ->and($movement->batch_id)->toBeNull();
});

test('strict mode blocks the serve atomically: unserved, undeducted, stock untouched', function () {
    [, $branch, $product, $manager] = stockWorld();
    $branch->forceFill(['inventory_strict_mode' => true])->save();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $batch = stockReceive($manager, $branch, $rice, 400_000, 4_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 1_000_000]]);

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $product->id, 'qty' => 1]], (string) Str::uuid());
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->readyItem($ticketItem);

    expect(fn () => app(KitchenActions::class)->serveItem($ticketItem->fresh()))
        ->toThrow(ValidationException::class);

    expect($ticketItem->fresh()->status)->toBe('ready')
        ->and($order->items->first()->fresh()->fulfilment_status)->toBe('ready')
        ->and(StockDeduction::query()->count())->toBe(0)
        ->and(StockAllocation::query()->count())->toBe(0)
        ->and(StockShortage::query()->count())->toBe(0)
        ->and(StockMovement::query()->where('type', '!=', 'receipt')->count())->toBe(0)
        ->and($batch->fresh()->remaining_milli)->toBe(400_000);

    // Once stock covers it, the same serve succeeds.
    stockReceive($manager, $branch, $rice, 600_000, 6_000);
    app(KitchenActions::class)->serveItem($ticketItem->fresh());
    expect($order->fresh()->fulfilment_status)->toBe('served')
        ->and(StockDeduction::query()->sole()->status)->toBe('posted');
});

test('missing recipe serves with a no_recipe deduction and no allocations', function () {
    [, $branch, $product] = stockWorld();

    stockServe($branch, $product);

    $deduction = StockDeduction::query()->sole();
    expect($deduction->status)->toBe('no_recipe')
        ->and($deduction->recipe_version_id)->toBeNull()
        ->and($deduction->total_cost_paisa)->toBe(0)
        ->and(StockAllocation::query()->count())->toBe(0)
        ->and(StockShortage::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('retried serve is exactly-once', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $batch = stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 300_000]]);

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $product->id, 'qty' => 1]], (string) Str::uuid());
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->readyItem($ticketItem);
    app(KitchenActions::class)->serveItem($ticketItem->fresh());
    // Lost-response retry of the same serve, and serve-all retry.
    app(KitchenActions::class)->serveItem($ticketItem->fresh());
    app(KitchenActions::class)->serveTicket($order->kitchenTickets->first()->fresh());

    expect(StockDeduction::query()->count())->toBe(1)
        ->and(StockAllocation::query()->count())->toBe(1)
        ->and($batch->fresh()->remaining_milli)->toBe(700_000);
});

test('wastage, modifier effects and item quantity shape the deduction', function () {
    [$tenant, $branch, $product, $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $batch = stockReceive($manager, $branch, $rice, 10_000_000, 100_000);
    $eggBatch = stockReceive($manager, $branch, $egg, 100_000, 10_000);

    $group = ModifierGroup::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'name_en' => 'Extras', 'name_bn' => 'x', 'max_select' => 5]);
    $extraRice = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'Extra rice', 'name_bn' => 'x', 'price_delta_minor' => 5000]);
    $noEgg = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'No egg', 'name_bn' => 'x', 'price_delta_minor' => 0]);

    stockRecipe($manager, $product, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 100_000, 'wastage_bp' => 1000], // +10%
        ['ingredient_id' => $egg->id, 'quantity_milli' => 2_000],
    ], [
        ['modifier_id' => $extraRice->id, 'ingredient_id' => $rice->id, 'effect_type' => 'add', 'quantity_milli' => 50_000],
        ['modifier_id' => $noEgg->id, 'ingredient_id' => $egg->id, 'effect_type' => 'remove', 'quantity_milli' => 5_000],
    ]);

    // qty 2: rice = 2 x (110,000 wastage-adjusted + 50,000 extra) = 320,000.
    // egg = 2 x max(0, 2,000 - 5,000) = 0 (remove clamps at zero).
    stockServe($branch, $product, 2, [$extraRice->id, $noEgg->id]);

    expect($batch->fresh()->remaining_milli)->toBe(10_000_000 - 320_000)
        ->and($eggBatch->fresh()->remaining_milli)->toBe(100_000)
        ->and(StockAllocation::query()->count())->toBe(1)
        ->and(StockShortage::query()->count())->toBe(0);
});

test('stock at another branch or tenant is never allocated', function () {
    [$tenant, $branch, $product, $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $otherBranch = $tenant->branches()->create(['name' => 'Banani', 'slug' => 'banani', 'is_active' => true]);
    $elsewhere = stockReceive($manager, $otherBranch, $rice, 5_000_000, 50_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 1_000_000]]);

    stockServe($branch, $product);

    expect(StockAllocation::query()->count())->toBe(0)
        ->and($elsewhere->fresh()->remaining_milli)->toBe(5_000_000)
        ->and(StockShortage::query()->sole()->quantity_milli)->toBe(1_000_000);
});

test('movements are append-only at model and database level', function () {
    [, $branch, , $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    $movement = StockMovement::query()->sole();

    expect(fn () => $movement->update(['quantity_milli' => 1]))->toThrow(ValidationException::class)
        ->and(fn () => $movement->delete())->toThrow(ValidationException::class)
        // Savepoints: a trigger rejection aborts the PostgreSQL
        // transaction unless it is nested.
        ->and(fn () => DB::transaction(fn () => DB::table('stock_movements')->where('id', $movement->id)->update(['quantity_milli' => 1])))
        ->toThrow(Exception::class)
        ->and(fn () => DB::transaction(fn () => DB::table('stock_movements')->where('id', $movement->id)->delete()))
        ->toThrow(Exception::class);
    expect(StockMovement::query()->sole()->quantity_milli)->toBe(1_000_000);
});

test('void before serve deducts nothing; void after serve is rejected and deduction stands', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 300_000]]);

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $product->id, 'qty' => 1]], (string) Str::uuid());
    app(OrderActions::class)->voidItem($order->items->first(), 'guest changed mind');
    expect(StockDeduction::query()->count())->toBe(0);

    $served = stockServe($branch, $product);
    expect(fn () => app(OrderActions::class)->voidItem($served->items->first(), 'too late'))
        ->toThrow(ValidationException::class);
    expect(StockDeduction::query()->count())->toBe(1)
        ->and(StockBatch::query()->sole()->remaining_milli)->toBe(700_000);
});

test('ledger reconciles per batch: movements sum to remaining', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $batch = stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 300_000]]);
    stockServe($branch, $product, 2);

    $sum = (int) StockMovement::query()->where('batch_id', $batch->id)->sum('quantity_milli');
    expect($sum)->toBe($batch->fresh()->remaining_milli)
        ->and($batch->fresh()->allocated_milli)->toBe(600_000);
});

test('fixture E2 overflow-scale valuation uses arbitrary precision', function () {
    // 11,000 kg at ৳9,000/kg: milli x micro product is 9.9e18,
    // beyond signed 64-bit. Expected 9,900,000,000 paisa.
    $batch = new StockBatch([
        'quantity_milli' => 11_000_000_000,
        'remaining_milli' => 11_000_000_000,
        'allocated_milli' => 0,
        'batch_value_paisa' => 9_900_000_000,
        'allocated_value_paisa' => 0,
    ]);

    expect(StockActions::cumulativeAllocationCost($batch, 11_000_000_000))->toBe(9_900_000_000)
        ->and(StockActions::unitCostMicro(11_000_000_000, 9_900_000_000))->toBe(900_000_000);
});

test('expires_at instant excludes a batch even before its expiry date ends', function () {
    [, $branch, $product, $manager] = stockWorld();
    $milk = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Milk', 'canonical_unit' => 'ml']);
    $stale = StockBatch::create([
        'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $milk->id,
        'received_at' => now()->subDay(), 'expiry_date' => Carbon::now('Asia/Dhaka')->addDay()->toDateString(),
        'expires_at' => now()->subMinute(),
        'quantity_milli' => 5_000_000, 'remaining_milli' => 5_000_000,
        'unit_cost_micro' => 1, 'batch_value_paisa' => 1, 'status' => 'active', 'source_type' => 'opening',
    ]);
    stockRecipe($manager, $product, [['ingredient_id' => $milk->id, 'quantity_milli' => 200_000]]);
    stockServe($branch, $product);

    expect(StockAllocation::query()->count())->toBe(0)
        ->and($stale->fresh()->remaining_milli)->toBe(5_000_000)
        ->and(StockShortage::query()->sole()->quantity_milli)->toBe(200_000);
});

test('deduction uses the order snapshot version, not a later published recipe', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $batch = stockReceive($manager, $branch, $rice, 5_000_000, 50_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 100_000]]);

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $product->id, 'qty' => 1]], (string) Str::uuid());
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 900_000]]);
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->readyItem($ticketItem);
    app(KitchenActions::class)->serveItem($ticketItem->fresh());

    expect($batch->fresh()->remaining_milli)->toBe(4_900_000);
});

test('strict mode with multiple ingredients allocates none when one is short', function () {
    [, $branch, $product, $manager] = stockWorld();
    $branch->forceFill(['inventory_strict_mode' => true])->save();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $riceBatch = stockReceive($manager, $branch, $rice, 5_000_000, 50_000);
    stockRecipe($manager, $product, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 100_000],
        ['ingredient_id' => $egg->id, 'quantity_milli' => 2_000],
    ]);

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $product->id, 'qty' => 1]], (string) Str::uuid());
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->readyItem($ticketItem);

    expect(fn () => app(KitchenActions::class)->serveItem($ticketItem->fresh()))
        ->toThrow(ValidationException::class);
    expect($riceBatch->fresh()->remaining_milli)->toBe(5_000_000)
        ->and(StockDeduction::query()->count())->toBe(0)
        ->and($ticketItem->fresh()->status)->toBe('ready');
});

test('offset expires_at and received_at are normalised to UTC instants', function () {
    [, $branch, $product, $manager] = stockWorld();
    $branch->forceFill(['timezone' => 'Asia/Dhaka'])->save();
    $milk = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Milk', 'canonical_unit' => 'ml']);

    Carbon::setTestNow(Carbon::parse('2026-12-29 12:00:00', 'UTC'));
    try {
        // 13:00 at -05:00 is 18:00 UTC; 17:00 at +06:00 is
        // 11:00 UTC. Naive storage would keep 13:00/17:00 and
        // expire/allocate at the wrong instant.
        $batch = stockReceive($manager, $branch, $milk, 1_000_000, 10_000, [
            'idempotency_key' => 'offset-1',
            'expires_at' => '2026-12-29T13:00:00-05:00',
            'received_at' => '2026-12-29T17:00:00+06:00',
        ]);
        expect(DB::table('stock_batches')->where('id', $batch->id)->value('expires_at'))
            ->toBe('2026-12-29 18:00:00')
            ->and(DB::table('stock_batches')->where('id', $batch->id)->value('received_at'))
            ->toBe('2026-12-29 11:00:00');

        // Same instants written with different offsets replay.
        $replay = stockReceive($manager, $branch, $milk, 1_000_000, 10_000, [
            'idempotency_key' => 'offset-1',
            'expires_at' => '2026-12-30T00:00:00+06:00',
            'received_at' => '2026-12-29T06:00:00-05:00',
        ]);
        expect($replay->id)->toBe($batch->id);

        // 14:00 UTC is past the naive 13:00 but before the true
        // 18:00 UTC expiry: the batch must still allocate.
        Carbon::setTestNow(Carbon::parse('2026-12-29 14:00:00', 'UTC'));
        stockRecipe($manager, $product, [['ingredient_id' => $milk->id, 'quantity_milli' => 200_000]]);
        stockServe($branch, $product);
        expect(StockAllocation::query()->sole()->batch_id)->toBe($batch->id)
            ->and(StockShortage::query()->count())->toBe(0);
    } finally {
        Carbon::setTestNow();
    }
});

test('historical pre-engine served item retry is a no-op, never a new deduction', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $batch = stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 300_000]]);

    // Simulate an item served before the stock engine existed:
    // served states with no deduction row. A post-engine serve
    // creates its deduction atomically, so served + no
    // deduction can only be historical.
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $product->id, 'qty' => 1]], (string) Str::uuid());
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->readyItem($ticketItem);
    $ticketItem->fresh()->forceFill(['status' => 'served'])->save();
    $order->items->first()->forceFill(['fulfilment_status' => 'served', 'served_at' => now()->subDays(30)])->save();

    app(KitchenActions::class)->serveItem($ticketItem->fresh());
    app(KitchenActions::class)->serveTicket($order->kitchenTickets->first()->fresh());

    expect(StockDeduction::query()->count())->toBe(0)
        ->and(StockAllocation::query()->count())->toBe(0)
        ->and(StockShortage::query()->count())->toBe(0)
        ->and($batch->fresh()->remaining_milli)->toBe(1_000_000);
});

test('receipt replay survives expiry and deactivation; changed reason conflicts', function () {
    [, $branch, , $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);

    Carbon::setTestNow(Carbon::parse('2026-12-29 12:00:00', 'UTC'));
    try {
        $first = stockReceive($manager, $branch, $rice, 1_000_000, 10_000, [
            'idempotency_key' => 'replay-1',
            'expiry_date' => '2026-12-30',
            'reason' => 'opening count',
        ]);

        // Days later the batch is expired and the ingredient
        // deactivated: an exact retry must still return the
        // original batch, not a validation error.
        $rice->forceFill(['is_active' => false])->save();
        Carbon::setTestNow(Carbon::parse('2027-01-05 12:00:00', 'UTC'));
        $retry = stockReceive($manager, $branch, $rice->fresh(), 1_000_000, 10_000, [
            'idempotency_key' => 'replay-1',
            'expiry_date' => '2026-12-30',
            'reason' => 'opening count',
        ]);
        expect($retry->id)->toBe($first->id)
            ->and(StockBatch::query()->count())->toBe(1)
            ->and(StockMovement::query()->count())->toBe(1);

        // Reason is part of the payload: same key, different
        // reason is a conflict.
        expect(fn () => stockReceive($manager, $branch, $rice->fresh(), 1_000_000, 10_000, [
            'idempotency_key' => 'replay-1',
            'expiry_date' => '2026-12-30',
            'reason' => 'something else',
        ]))->toThrow(ValidationException::class);
        expect(StockBatch::query()->count())->toBe(1);
    } finally {
        Carbon::setTestNow();
    }
});

test('modifier effects net as a signed sum clamped once, deterministically', function () {
    [$tenant, $branch, $product, $manager] = stockWorld();
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $eggBatch = stockReceive($manager, $branch, $egg, 100_000, 10_000);

    $group = ModifierGroup::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'name_en' => 'Extras', 'name_bn' => 'x', 'max_select' => 5]);
    $noEgg = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'No egg', 'name_bn' => 'x', 'price_delta_minor' => 0]);
    $extraEgg = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'Extra egg', 'name_bn' => 'x', 'price_delta_minor' => 5000]);

    // Base 2, remove 5, add 3: signed sum 2-5+3 = 0. Sequential
    // clamping would give max(0,2-5)+3 = 3 depending on order.
    stockRecipe($manager, $product, [
        ['ingredient_id' => $egg->id, 'quantity_milli' => 2_000],
    ], [
        ['modifier_id' => $noEgg->id, 'ingredient_id' => $egg->id, 'effect_type' => 'remove', 'quantity_milli' => 5_000],
        ['modifier_id' => $extraEgg->id, 'ingredient_id' => $egg->id, 'effect_type' => 'add', 'quantity_milli' => 3_000],
    ]);

    stockServe($branch, $product, 1, [$noEgg->id, $extraEgg->id]);

    expect($eggBatch->fresh()->remaining_milli)->toBe(100_000)
        ->and(StockAllocation::query()->count())->toBe(0)
        ->and(StockShortage::query()->count())->toBe(0);
});

test('modifier effect overflow is a checked validation error, not a float', function () {
    [$tenant, $branch, $product, $manager] = stockWorld();
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $eggBatch = stockReceive($manager, $branch, $egg, 100_000, 10_000);

    $group = ModifierGroup::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'name_en' => 'Extras', 'name_bn' => 'x', 'max_select' => 5]);
    $huge = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'Huge', 'name_bn' => 'x', 'price_delta_minor' => 0]);

    stockRecipe($manager, $product, [
        ['ingredient_id' => $egg->id, 'quantity_milli' => 2_000],
    ], [
        ['modifier_id' => $huge->id, 'ingredient_id' => $egg->id, 'effect_type' => 'add', 'quantity_milli' => PHP_INT_MAX],
    ]);

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $product->id, 'qty' => 2, 'modifiers' => [$huge->id]]], (string) Str::uuid());
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->readyItem($ticketItem);

    expect(fn () => app(KitchenActions::class)->serveItem($ticketItem->fresh()))
        ->toThrow(ValidationException::class);
    expect($ticketItem->fresh()->status)->toBe('ready')
        ->and(StockDeduction::query()->count())->toBe(0)
        ->and($eggBatch->fresh()->remaining_milli)->toBe(100_000);
});

test('deleting a staff membership preserves the append-only ledger', function () {
    [, $branch, , $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    $movement = StockMovement::query()->sole();
    expect($movement->actor_membership_id)->toBe($manager->id);

    // SET NULL on delete would UPDATE the ledger and trip the
    // append-only trigger; attribution is historical and the
    // membership must be deletable without touching movements.
    $manager->delete();

    expect(TenantMembership::query()->whereKey($manager->id)->exists())->toBeFalse()
        ->and(StockMovement::query()->sole()->actor_membership_id)->toBe($manager->id)
        ->and(StockMovement::query()->sole()->quantity_milli)->toBe(1_000_000);
});

test('stock cost helpers reject overflow and invalid inputs as validation errors', function () {
    // Unit-cost micro figure beyond int64: checked, not float.
    expect(fn () => StockActions::unitCostMicro(1, PHP_INT_MAX))
        ->toThrow(ValidationException::class)
        // Zero/negative quantity must not reach bcdiv.
        ->and(fn () => StockActions::unitCostMicro(0, 100))
        ->toThrow(ValidationException::class)
        ->and(fn () => StockActions::unitCostMicro(-1000, 100))
        ->toThrow(ValidationException::class)
        ->and(fn () => StockActions::unitCostMicro(1000, -1))
        ->toThrow(ValidationException::class);

    $batch = new StockBatch([
        'quantity_milli' => 1000, 'remaining_milli' => 1000, 'allocated_milli' => 0,
        'batch_value_paisa' => PHP_INT_MAX, 'allocated_value_paisa' => 0,
    ]);
    expect(StockActions::cumulativeAllocationCost($batch, 1000))->toBe(PHP_INT_MAX)
        ->and(fn () => StockActions::cumulativeAllocationCost($batch, -1))
        ->toThrow(ValidationException::class);

    // Corrupt already-allocated value above the cumulative
    // value must not yield a negative allocation cost.
    $corrupt = new StockBatch([
        'quantity_milli' => 1000, 'remaining_milli' => 500, 'allocated_milli' => 500,
        'batch_value_paisa' => 100, 'allocated_value_paisa' => 10_000,
    ]);
    expect(fn () => StockActions::cumulativeAllocationCost($corrupt, 500))
        ->toThrow(ValidationException::class);

    // Receipt whose unit-cost figure cannot be represented:
    // rejected unchanged, no batch or movement minted.
    [, $branch, , $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    expect(fn () => stockReceive($manager, $branch, $rice, 1, PHP_INT_MAX))
        ->toThrow(ValidationException::class);
    expect(StockBatch::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('deduction total cost overflow is checked bcmath and rolls the serve back', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    // Each batch alone is representable (5e18 paisa, unit-cost
    // micro 1e12); the two-ingredient total 1e19 exceeds int64.
    // Plain PHP addition would silently become a float.
    $riceBatch = stockReceive($manager, $branch, $rice, 5_000_000_000_000_000, 5_000_000_000_000_000_000);
    $eggBatch = stockReceive($manager, $branch, $egg, 5_000_000_000_000_000, 5_000_000_000_000_000_000);
    stockRecipe($manager, $product, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 5_000_000_000_000_000],
        ['ingredient_id' => $egg->id, 'quantity_milli' => 5_000_000_000_000_000],
    ]);

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $product->id, 'qty' => 1]], (string) Str::uuid());
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->readyItem($ticketItem);

    expect(fn () => app(KitchenActions::class)->serveItem($ticketItem->fresh()))
        ->toThrow(ValidationException::class);
    expect($ticketItem->fresh()->status)->toBe('ready')
        ->and(StockDeduction::query()->count())->toBe(0)
        ->and(StockAllocation::query()->count())->toBe(0)
        ->and($riceBatch->fresh()->remaining_milli)->toBe(5_000_000_000_000_000)
        ->and($eggBatch->fresh()->remaining_milli)->toBe(5_000_000_000_000_000)
        ->and($riceBatch->fresh()->allocated_value_paisa)->toBe(0);
});
