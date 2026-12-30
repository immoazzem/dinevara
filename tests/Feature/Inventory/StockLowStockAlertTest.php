<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Actions\StockActions;
use App\Modules\Inventory\Models\BranchIngredientReorderPoint;
use App\Modules\Inventory\Models\StockAlert;
use App\Modules\Inventory\Models\StockBatch;
use App\Support\Models\DomainEventOutbox;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function lowStockIngredient($manager, string $name = 'Rice')
{
    return app(RecipeActions::class)->createIngredient($manager, ['name_en' => $name, 'canonical_unit' => 'g']);
}

function lowStockWaste($actor, $branch, $ingredient, int $qty, array $extra = [])
{
    return app(StockActions::class)->recordMovement($actor, $branch, $ingredient, array_merge([
        'type' => 'waste', 'quantity_milli' => $qty, 'reason' => 'preparation_loss',
        'idempotency_key' => 'low-waste:'.Str::uuid(),
    ], $extra));
}

test('low-stock alert opens once below reorder point, closes above it, and reopens on next crossing', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = lowStockIngredient($manager);
    stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    app(StockActions::class)->setReorderPoint($manager, $branch, $rice, 500_000);
    expect(StockAlert::query()->count())->toBe(0);

    lowStockWaste($cashier, $branch, $rice, 500_000); // exactly at point: not below
    expect(StockAlert::query()->count())->toBe(0);

    lowStockWaste($cashier, $branch, $rice, 100_000, ['idempotency_key' => 'cross-1']); // 400k
    lowStockWaste($cashier, $branch, $rice, 100_000, ['idempotency_key' => 'cross-1']); // replay
    lowStockWaste($cashier, $branch, $rice, 100_000); // 300k, still same crossing
    $alert = StockAlert::query()->sole();
    expect($alert->status)->toBe('open')
        ->and($alert->reorder_point_milli)->toBe(500_000)
        ->and($alert->opened_available_milli)->toBe(400_000)
        ->and(DomainEventOutbox::query()->where('event_type', 'inventory.low_stock.opened')->count())->toBe(1);

    stockReceive($manager, $branch, $rice, 200_000, 2_000); // exactly 500k: not above, stays open
    expect($alert->fresh()->status)->toBe('open');
    stockReceive($manager, $branch, $rice, 1_000, 10); // 501k closes
    expect($alert->fresh()->status)->toBe('closed')
        ->and($alert->fresh()->closed_available_milli)->toBe(501_000)
        ->and(DomainEventOutbox::query()->where('event_type', 'inventory.low_stock.closed')->count())->toBe(1);

    lowStockWaste($cashier, $branch, $rice, 2_000); // 499k: new crossing
    expect(StockAlert::query()->where('status', 'open')->count())->toBe(1)
        ->and(StockAlert::query()->count())->toBe(2)
        ->and(DomainEventOutbox::query()->where('event_type', 'inventory.low_stock.opened')->count())->toBe(2);
});

test('setting or raising a reorder point evaluates immediately; lowering or removing closes', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = lowStockIngredient($manager);
    stockReceive($manager, $branch, $rice, 400_000, 4_000);

    app(StockActions::class)->setReorderPoint($manager, $branch, $rice, 500_000);
    expect(StockAlert::query()->where('status', 'open')->count())->toBe(1);

    app(StockActions::class)->setReorderPoint($manager, $branch, $rice, 300_000);
    expect(StockAlert::query()->where('status', 'open')->count())->toBe(0)
        ->and(BranchIngredientReorderPoint::query()->sole()->reorder_point_milli)->toBe(300_000);

    app(StockActions::class)->setReorderPoint($manager, $branch, $rice, 500_000);
    expect(StockAlert::query()->where('status', 'open')->count())->toBe(1);
    expect(app(StockActions::class)->setReorderPoint($manager, $branch, $rice, null))->toBeNull()
        ->and(StockAlert::query()->where('status', 'open')->count())->toBe(0)
        ->and(BranchIngredientReorderPoint::query()->count())->toBe(0);

    // Cashier cannot configure; negative rejected; both unchanged.
    expect(fn () => app(StockActions::class)->setReorderPoint($cashier, $branch, $rice, 100_000))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(StockActions::class)->setReorderPoint($manager, $branch, $rice, -1))
        ->toThrow(ValidationException::class);
    expect(BranchIngredientReorderPoint::query()->count())->toBe(0);
});

test('serve deduction and expiry sweep evaluate alerts; expired stock is not available', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = lowStockIngredient($manager);
    $egg = lowStockIngredient($manager, 'Egg');
    stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    app(StockActions::class)->setReorderPoint($manager, $branch, $rice, 500_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 600_000]]);
    stockServe($branch, $product);
    expect(StockAlert::query()->where('ingredient_id', $rice->id)->where('status', 'open')->count())->toBe(1);

    // Egg: 600k on paper but expired yesterday; sweep marks it
    // and the alert opens because available excludes expired.
    StockBatch::create([
        'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $egg->id,
        'received_at' => now()->subDays(5), 'expiry_date' => Carbon::now('Asia/Dhaka')->subDay()->toDateString(),
        'quantity_milli' => 600_000, 'remaining_milli' => 600_000, 'allocated_milli' => 0,
        'unit_cost_micro' => 1, 'batch_value_paisa' => 6_000, 'allocated_value_paisa' => 0,
        'status' => 'active', 'source_type' => 'opening',
    ]);
    app(StockActions::class)->setReorderPoint($manager, $branch, $egg, 500_000);
    expect(StockAlert::query()->where('ingredient_id', $egg->id)->where('status', 'open')->count())->toBe(1)
        ->and(app(StockActions::class)->markExpiredBatches($branch))->toBe(1)
        ->and(StockAlert::query()->where('ingredient_id', $egg->id)->count())->toBe(1);
});

test('reorder points are branch-scoped and cross-tenant or unassigned actors are denied', function () {
    [$tenant, $branch, , $manager] = stockWorld();
    $otherBranch = $tenant->branches()->create(['name' => 'Second', 'slug' => 'second', 'is_active' => true]);
    $rice = lowStockIngredient($manager);
    stockReceive($manager, $branch, $rice, 400_000, 4_000);
    app(StockActions::class)->setReorderPoint($manager, $branch, $rice, 500_000);
    expect(StockAlert::query()->where('branch_id', $branch->id)->where('status', 'open')->count())->toBe(1)
        ->and(StockAlert::query()->where('branch_id', $otherBranch->id)->count())->toBe(0);

    $assignedElsewhere = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'manager', 'branch_id' => $otherBranch->id,
    ]);
    expect(fn () => app(StockActions::class)->setReorderPoint($assignedElsewhere, $branch, $rice, 1))
        ->toThrow(AuthorizationException::class);
    expect(BranchIngredientReorderPoint::query()->sole()->reorder_point_milli)->toBe(500_000);
});

test('expiry crossing before a restoring receipt still opens then closes the alert', function () {
    [, $branch, , $manager] = stockWorld();
    $rice = lowStockIngredient($manager);
    $egg = lowStockIngredient($manager, 'Egg');
    foreach ([$rice, $egg] as $ingredient) {
        stockReceive($manager, $branch, $ingredient, 600_000, 6_000, [
            'expires_at' => now()->addHour()->toIso8601String(),
        ]);
        app(StockActions::class)->setReorderPoint($manager, $branch, $ingredient, 500_000);
    }
    expect(StockAlert::query()->count())->toBe(0);

    // Both batches expire with no sweep/movement: available
    // crosses 600k -> 0 by the clock alone. The restoring
    // receipt must record that crossing (open at 0) before its
    // own quantity closes it again; landing exactly on the
    // point leaves the opened alert open.
    Carbon::setTestNow(now()->addHours(2));
    try {
        stockReceive($manager, $branch, $rice, 600_000, 6_000);
        stockReceive($manager, $branch, $egg, 500_000, 5_000);
    } finally {
        Carbon::setTestNow();
    }

    $riceAlert = StockAlert::query()->where('ingredient_id', $rice->id)->sole();
    expect($riceAlert->status)->toBe('closed')
        ->and($riceAlert->opened_available_milli)->toBe(0)
        ->and($riceAlert->closed_available_milli)->toBe(600_000);
    $eggAlert = StockAlert::query()->where('ingredient_id', $egg->id)->sole();
    expect($eggAlert->status)->toBe('open')
        ->and($eggAlert->opened_available_milli)->toBe(0);
    expect(DomainEventOutbox::query()->where('event_type', 'inventory.low_stock.opened')->count())->toBe(2)
        ->and(DomainEventOutbox::query()->where('event_type', 'inventory.low_stock.closed')->count())->toBe(1);
});
