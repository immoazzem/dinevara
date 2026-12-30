<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Actions\StockActions;
use App\Modules\Inventory\Models\StockAllocation;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockDeduction;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockShortage;
use App\Modules\Tenancy\TenantSettings;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function wasteIngredient($manager, string $name = 'Rice')
{
    return app(RecipeActions::class)->createIngredient($manager, ['name_en' => $name, 'canonical_unit' => 'g']);
}

function wasteRecord($actor, $branch, $ingredient, int $qty, array $extra = [])
{
    return app(StockActions::class)->recordMovement($actor, $branch, $ingredient, array_merge([
        'type' => 'waste',
        'quantity_milli' => $qty,
        'reason' => 'preparation_loss',
        'idempotency_key' => 'waste:'.Str::uuid(),
    ], $extra));
}

test('cashier records FEFO waste within BDT 500, idempotently, ledger reconciles', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = wasteIngredient($manager);
    $later = stockReceive($manager, $branch, $rice, 1_000_000, 20_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addWeek()->toDateString()]);
    $soon = stockReceive($manager, $branch, $rice, 1_000_000, 10_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addDay()->toDateString()]);

    $movements = wasteRecord($cashier, $branch, $rice, 1_200_000, ['idempotency_key' => 'waste-1']);
    $retry = wasteRecord($cashier, $branch, $rice, 1_200_000, ['idempotency_key' => 'waste-1']);

    expect($movements->pluck('batch_id')->all())->toBe([$soon->id, $later->id])
        ->and($movements->pluck('quantity_milli')->all())->toBe([-1_000_000, -200_000])
        ->and($movements->pluck('cost_paisa')->all())->toBe([-10_000, -4_000])
        ->and($retry->pluck('id')->all())->toBe($movements->pluck('id')->all())
        ->and(StockMovement::query()->where('type', 'waste')->count())->toBe(2)
        ->and($soon->fresh()->remaining_milli)->toBe(0)
        ->and($later->fresh()->remaining_milli)->toBe(800_000)
        // Physical identity per batch: movements sum to remaining.
        ->and((int) StockMovement::query()->where('batch_id', $later->id)->sum('quantity_milli'))->toBe(800_000);

    expect(fn () => wasteRecord($cashier, $branch, $rice, 100_000, ['idempotency_key' => 'waste-1']))
        ->toThrow(ValidationException::class);
});

test('waste thresholds: cashier above BDT 500 denied, manager above BDT 5000 denied, owner allowed, all unchanged on denial', function () {
    [$tenant, $branch, , $manager, $cashier] = stockWorld();
    $owner = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'owner']);
    $waiter = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'waiter']);
    $rice = wasteIngredient($manager);
    // 1,000g worth ৳600: wasting all is above cashier threshold.
    $batch = stockReceive($manager, $branch, $rice, 1_000_000, 60_000);

    expect(fn () => wasteRecord($waiter, $branch, $rice, 1_000))->toThrow(AuthorizationException::class)
        ->and(fn () => wasteRecord($cashier, $branch, $rice, 1_000_000))->toThrow(AuthorizationException::class);
    expect($batch->fresh()->remaining_milli)->toBe(1_000_000)
        ->and(StockMovement::query()->where('type', 'waste')->count())->toBe(0);

    wasteRecord($manager, $branch, $rice, 1_000_000);
    expect($batch->fresh()->remaining_milli)->toBe(0);

    // ৳6,000 batch: manager ceiling is ৳5,000, owner may write off.
    $big = stockReceive($manager, $branch, $rice, 1_000_000, 600_000);
    expect(fn () => wasteRecord($manager, $branch, $rice, 1_000_000, ['type' => 'spoilage', 'reason' => 'damaged']))
        ->toThrow(AuthorizationException::class);
    expect($big->fresh()->remaining_milli)->toBe(1_000_000);
    wasteRecord($owner, $branch, $rice, 1_000_000, ['type' => 'spoilage', 'reason' => 'damaged']);
    expect($big->fresh()->remaining_milli)->toBe(0)
        ->and(StockMovement::query()->where('type', 'spoilage')->sole()->cost_paisa)->toBe(-600_000);
});

test('waste beyond available stock is rejected whole and creates no shortage', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = wasteIngredient($manager);
    $batch = stockReceive($manager, $branch, $rice, 400_000, 4_000);

    expect(fn () => wasteRecord($cashier, $branch, $rice, 600_000))->toThrow(ValidationException::class)
        ->and(fn () => wasteRecord($cashier, $branch, $rice, 0))->toThrow(ValidationException::class)
        ->and(fn () => wasteRecord($cashier, $branch, $rice, 1_000, ['reason' => '']))->toThrow(ValidationException::class);
    expect($batch->fresh()->remaining_milli)->toBe(400_000)
        ->and(StockShortage::query()->count())->toBe(0)
        ->and(StockMovement::query()->where('type', 'waste')->count())->toBe(0);
});

test('waste against a served item is informational only and never re-deducts', function () {
    [, $branch, $product, $manager, $cashier] = stockWorld();
    $rice = wasteIngredient($manager);
    $batch = stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 600_000]]);
    $order = stockServe($branch, $product);
    $item = $order->items->first();

    $movements = wasteRecord($cashier, $branch, $rice, 600_000, [
        'reason' => 'dropped', 'order_item_id' => $item->id, 'idempotency_key' => 'served-waste-1',
    ]);

    expect($movements)->toHaveCount(1)
        ->and($movements->first()->quantity_milli)->toBe(0)
        ->and($movements->first()->cost_paisa)->toBe(0)
        ->and($movements->first()->batch_id)->toBeNull()
        ->and($movements->first()->deduction_id)->toBe(StockDeduction::query()->sole()->id)
        ->and($batch->fresh()->remaining_milli)->toBe(400_000)
        ->and(StockShortage::query()->count())->toBe(0);
});

test('expiry write-off targets the actual expired batch only, once, at preserved remaining value', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = wasteIngredient($manager);
    $fresh = stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    $expired = StockBatch::create([
        'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
        'received_at' => now()->subDays(5), 'expiry_date' => Carbon::now('Asia/Dhaka')->subDay()->toDateString(),
        'quantity_milli' => 3_000, 'remaining_milli' => 2_000, 'allocated_milli' => 1_000,
        'unit_cost_micro' => 1, 'batch_value_paisa' => 10_000, 'allocated_value_paisa' => 3_333,
        'status' => 'active', 'source_type' => 'opening',
    ]);

    // Not-yet-expired batch cannot use the expiry path.
    expect(fn () => app(StockActions::class)->writeOffExpiredBatch($manager, $fresh, ['idempotency_key' => 'exp-fresh']))
        ->toThrow(ValidationException::class);

    $movement = app(StockActions::class)->writeOffExpiredBatch($cashier, $expired, ['idempotency_key' => 'exp-1']);
    $retry = app(StockActions::class)->writeOffExpiredBatch($cashier, $expired->fresh(), ['idempotency_key' => 'exp-1']);

    expect($movement->type)->toBe('spoilage')
        ->and($movement->reason)->toBe('expiry')
        ->and($movement->quantity_milli)->toBe(-2_000)
        ->and($movement->cost_paisa)->toBe(-6_667)
        ->and($retry->id)->toBe($movement->id)
        ->and($expired->fresh()->remaining_milli)->toBe(0)
        ->and($expired->fresh()->status)->toBe('written_off')
        ->and($expired->fresh()->allocated_value_paisa)->toBe(10_000)
        ->and($fresh->fresh()->remaining_milli)->toBe(1_000_000);

    expect(fn () => app(StockActions::class)->writeOffExpiredBatch($manager, $expired->fresh(), ['idempotency_key' => 'exp-2']))
        ->toThrow(ValidationException::class);
});

test('markExpiredBatches flips only expired active batches, no movements', function () {
    [, $branch, , $manager] = stockWorld();
    $rice = wasteIngredient($manager);
    $fresh = stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    $expired = StockBatch::create([
        'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
        'received_at' => now()->subDays(5), 'expires_at' => now()->subHour(),
        'quantity_milli' => 1_000, 'remaining_milli' => 1_000,
        'unit_cost_micro' => 1, 'batch_value_paisa' => 100, 'status' => 'active', 'source_type' => 'opening',
    ]);

    expect(app(StockActions::class)->markExpiredBatches($branch))->toBe(1)
        ->and($expired->fresh()->status)->toBe('expired')
        ->and($fresh->fresh()->status)->toBe('active')
        ->and(app(StockActions::class)->markExpiredBatches($branch))->toBe(0)
        ->and(StockMovement::query()->where('type', 'spoilage')->count())->toBe(0);

    // An expired-status batch can still be written off.
    app(StockActions::class)->writeOffExpiredBatch($manager, $expired->fresh(), ['idempotency_key' => 'exp-marked']);
    expect($expired->fresh()->status)->toBe('written_off');
});

test('shortage resolution by allocating a later receipt: correcting movements, deduction cost completed', function () {
    [, $branch, $product, $manager, $cashier] = stockWorld();
    $rice = wasteIngredient($manager);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 1_000_000]]);
    stockServe($branch, $product); // no stock: full shortage
    $shortage = StockShortage::query()->sole();
    expect(StockDeduction::query()->sole()->status)->toBe('shortage');

    // Later receipt does not auto-resolve.
    $batch = stockReceive($manager, $branch, $rice, 2_000_000, 20_000);
    expect($shortage->fresh()->status)->toBe('unresolved');

    expect(fn () => app(StockActions::class)->resolveShortage($cashier, $shortage, [
        'mode' => 'allocate', 'reason' => 'found stock', 'idempotency_key' => 'res-1',
    ]))->toThrow(AuthorizationException::class);

    $resolved = app(StockActions::class)->resolveShortage($manager, $shortage, [
        'mode' => 'allocate', 'reason' => 'found stock', 'idempotency_key' => 'res-1',
    ]);
    $retry = app(StockActions::class)->resolveShortage($manager, $shortage->fresh(), [
        'mode' => 'allocate', 'reason' => 'found stock', 'idempotency_key' => 'res-1',
    ]);

    expect($resolved->status)->toBe('resolved')
        ->and($retry->id)->toBe($resolved->id)
        ->and($batch->fresh()->remaining_milli)->toBe(1_000_000)
        ->and(StockDeduction::query()->sole()->status)->toBe('posted')
        ->and(StockDeduction::query()->sole()->total_cost_paisa)->toBe(10_000)
        ->and(StockMovement::query()->where('type', 'shortage_resolution')->count())->toBe(1)
        ->and($resolved->resolved_by_movement_id)->toBe(StockMovement::query()->where('type', 'shortage_resolution')->sole()->id);

    expect(fn () => app(StockActions::class)->resolveShortage($manager, $shortage->fresh(), [
        'mode' => 'accept', 'reason' => 'again', 'idempotency_key' => 'res-2',
    ]))->toThrow(ValidationException::class);
});

test('shortage resolution by accepting variance touches no stock; allocate without stock fails unchanged', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = wasteIngredient($manager);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 500_000]]);
    stockServe($branch, $product);
    $shortage = StockShortage::query()->sole();

    expect(fn () => app(StockActions::class)->resolveShortage($manager, $shortage, [
        'mode' => 'allocate', 'reason' => 'try', 'idempotency_key' => 'res-a',
    ]))->toThrow(ValidationException::class);
    expect($shortage->fresh()->status)->toBe('unresolved');

    $resolved = app(StockActions::class)->resolveShortage($manager, $shortage, [
        'mode' => 'accept', 'reason' => 'accepted variance', 'idempotency_key' => 'res-b',
    ]);
    expect($resolved->status)->toBe('resolved')
        ->and(StockBatch::query()->count())->toBe(0)
        ->and(StockDeduction::query()->sole()->status)->toBe('posted')
        ->and(StockMovement::query()->where('type', 'shortage_resolution')->sole()->quantity_milli)->toBe(0);
});

test('late shortage allocation creates allocation rows reconciling deduction and batch', function () {
    [, $branch, $product, $manager] = stockWorld();
    $rice = wasteIngredient($manager);
    $first = stockReceive($manager, $branch, $rice, 400_000, 4_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 1_000_000]]);
    stockServe($branch, $product);
    $shortage = StockShortage::query()->sole();
    $later = stockReceive($manager, $branch, $rice, 1_000_000, 20_000);

    app(StockActions::class)->resolveShortage($manager, $shortage, [
        'mode' => 'allocate', 'reason' => 'found stock', 'idempotency_key' => 'late-alloc-1',
    ]);

    $deduction = StockDeduction::query()->sole();
    $allocations = StockAllocation::query()->orderBy('batch_id')->get();
    expect($allocations->pluck('batch_id')->all())->toBe([$first->id, $later->id])
        ->and($allocations->pluck('quantity_milli')->all())->toBe([400_000, 600_000])
        ->and($allocations->pluck('cost_paisa')->all())->toBe([4_000, 12_000])
        ->and((int) $allocations->sum('cost_paisa'))->toBe($deduction->total_cost_paisa)
        ->and($deduction->total_cost_paisa)->toBe(16_000)
        ->and((int) StockMovement::query()->where('batch_id', $later->id)->sum('quantity_milli'))->toBe($later->fresh()->remaining_milli);
});

test('generic expiry spoilage cannot consume unexpired FEFO stock', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = wasteIngredient($manager);
    $batch = stockReceive($manager, $branch, $rice, 1_000_000, 10_000);

    expect(fn () => wasteRecord($cashier, $branch, $rice, 100_000, [
        'type' => 'spoilage', 'reason' => 'expiry', 'idempotency_key' => 'generic-expiry',
    ]))->toThrow(ValidationException::class)
        ->and(fn () => app(StockActions::class)->writeOffExpiredBatch($manager, $batch, [
            'reason' => 'damaged', 'idempotency_key' => 'writeoff-wrong-reason',
        ]))->toThrow(ValidationException::class);
    expect($batch->fresh()->remaining_milli)->toBe(1_000_000)
        ->and(StockMovement::query()->where('type', 'spoilage')->count())->toBe(0);
});

test('tenant idempotency keys cannot cross inventory actions', function () {
    [, $branch, $product, $manager, $cashier] = stockWorld();
    $rice = wasteIngredient($manager);
    stockReceive($manager, $branch, $rice, 1_000_000, 10_000, ['idempotency_key' => 'shared-key']);

    expect(fn () => wasteRecord($cashier, $branch, $rice, 100_000, ['idempotency_key' => 'shared-key']))
        ->toThrow(ValidationException::class);
    wasteRecord($cashier, $branch, $rice, 100_000, ['idempotency_key' => 'waste-key']);
    expect(fn () => stockReceive($manager, $branch, $rice, 100_000, 1_000, ['idempotency_key' => 'waste-key']))
        ->toThrow(ValidationException::class)
        ->and(fn () => wasteRecord($cashier, $branch, $rice, 100_000, ['idempotency_key' => 'serve:order-item:999']))
        ->toThrow(ValidationException::class);

    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 2_000_000]]);
    stockServe($branch, $product);
    $shortage = StockShortage::query()->sole();
    expect(fn () => app(StockActions::class)->resolveShortage($manager, $shortage, [
        'mode' => 'accept', 'reason' => 'variance', 'idempotency_key' => 'waste-key',
    ]))->toThrow(ValidationException::class);
    expect($shortage->fresh()->status)->toBe('unresolved');
    app(StockActions::class)->resolveShortage($manager, $shortage, [
        'mode' => 'accept', 'reason' => 'variance', 'idempotency_key' => 'resolution-key',
    ]);
    expect(fn () => wasteRecord($cashier, $branch, $rice, 100_000, ['idempotency_key' => 'resolution-key']))
        ->toThrow(ValidationException::class);
});

test('write-off thresholds are tenant configurable with branch override', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = wasteIngredient($manager);
    $batch = stockReceive($manager, $branch, $rice, 1_000_000, 20_000); // BDT 200
    $settings = app(TenantSettings::class);
    $settings->set('inventory.waste_threshold_paisa', 10_000); // BDT 100 tenant-wide

    expect(fn () => wasteRecord($cashier, $branch, $rice, 1_000_000))->toThrow(AuthorizationException::class);
    expect($batch->fresh()->remaining_milli)->toBe(1_000_000);

    $settings->set('inventory.waste_threshold_paisa', 30_000, $branch->id); // branch wins
    wasteRecord($cashier, $branch, $rice, 1_000_000);
    expect($batch->fresh()->remaining_milli)->toBe(0);

    $settings->set('inventory.waste_threshold_paisa', 10_000, $branch->id);
    $settings->set('inventory.manager_writeoff_ceiling_paisa', 15_000, $branch->id);
    $big = stockReceive($manager, $branch, $rice, 1_000_000, 20_000);
    expect(fn () => wasteRecord($manager, $branch, $rice, 1_000_000, ['type' => 'spoilage', 'reason' => 'damaged']))
        ->toThrow(AuthorizationException::class);
    expect($big->fresh()->remaining_milli)->toBe(1_000_000);
});

test('scheduled expiry sweep command marks expired batches', function () {
    [, $branch, , $manager] = stockWorld();
    $rice = wasteIngredient($manager);
    $expired = StockBatch::create([
        'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
        'received_at' => now()->subDays(5), 'expires_at' => now()->subHour(),
        'quantity_milli' => 1_000, 'remaining_milli' => 1_000,
        'unit_cost_micro' => 1, 'batch_value_paisa' => 100, 'status' => 'active', 'source_type' => 'opening',
    ]);

    $this->artisan('inventory:mark-expired-batches')->assertSuccessful();
    expect($expired->fresh()->status)->toBe('expired');
    $this->artisan('schedule:list')->expectsOutputToContain('inventory:mark-expired-batches')->assertSuccessful();
});

test('registry backfill classifies expiry write-offs and never lets legacy reserved keys block serves', function () {
    [$tenant, $branch, $product, $manager] = stockWorld();
    $rice = wasteIngredient($manager);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 500_000]]);
    stockServe($branch, $product); // shortage + deduction with internal serve: key
    $deduction = StockDeduction::query()->sole();
    $shortage = StockShortage::query()->sole();
    // Legacy rows written before the serve: prefix was reserved
    // for internal deductions (and before the registry existed).
    $shortage->forceFill([
        'resolution_idempotency_key' => 'serve:legacy-resolution',
        'resolution_payload_hash' => 'legacy-resolution-hash',
    ])->save();

    $legacyBatch = function (?string $key, string $hash, array $extra = []) use ($tenant, $branch, $rice) {
        return StockBatch::create(array_merge([
            'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
            'received_at' => now()->subDays(5),
            'quantity_milli' => 1_000, 'remaining_milli' => 1_000,
            'unit_cost_micro' => 1, 'batch_value_paisa' => 100,
            'status' => 'active', 'source_type' => 'opening',
            'idempotency_key' => $key, 'payload_hash' => $hash,
        ], $extra));
    };
    $legacyBatch('legacy-receipt', 'receipt-hash');
    $legacyBatch('serve:order-item:999999', 'future-reserved-hash');
    $legacyBatch($deduction->idempotency_key, 'reserved-collision-hash');
    $expiredBatch = $legacyBatch('legacy-expiry-batch', 'expiry-batch-hash', [
        'expiry_date' => Carbon::now('Asia/Dhaka')->subDay()->toDateString(),
        'remaining_milli' => 0, 'allocated_milli' => 1_000,
        'allocated_value_paisa' => 100, 'status' => 'written_off',
    ]);

    $legacyMovement = function (array $attrs) use ($tenant, $branch, $rice) {
        return StockMovement::create(array_merge([
            'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
            'batch_id' => null, 'quantity_milli' => 0, 'cost_paisa' => 0,
            'business_date' => now('Asia/Dhaka')->toDateString(),
            'created_at' => now(),
        ], $attrs));
    };
    $expiryMovement = $legacyMovement([
        'batch_id' => $expiredBatch->id, 'type' => 'spoilage', 'reason' => 'expiry',
        'quantity_milli' => -1_000, 'cost_paisa' => -100,
        'reference_type' => 'stock_batch', 'reference_id' => $expiredBatch->id,
        'idempotency_key' => 'legacy-expiry',
        'payload_hash' => hash('sha256', json_encode(['expiry_writeoff', $expiredBatch->id, 'expiry'], JSON_THROW_ON_ERROR)),
    ]);
    $legacyMovement([
        'type' => 'shortage_resolution', 'reason' => 'found stock',
        'reference_type' => 'stock_shortage', 'reference_id' => $shortage->id,
        'idempotency_key' => 'legacy-resolution-movement', 'payload_hash' => 'resolution-movement-hash',
    ]);
    $legacyMovement([
        'type' => 'waste', 'reason' => 'dropped',
        'idempotency_key' => 'legacy-waste', 'payload_hash' => 'waste-hash',
    ]);
    $legacyMovement([
        'type' => 'waste', 'reason' => 'dropped',
        'idempotency_key' => 'serve:legacy-movement', 'payload_hash' => 'reserved-movement-hash',
    ]);

    $migration = require database_path('migrations/2026_12_29_000030_create_stock_idempotency_keys_table.php');
    $migration->down();
    $migration->up();

    $registry = DB::table('stock_idempotency_keys')
        ->where('tenant_id', $tenant->id)
        ->pluck('action', 'idempotency_key')
        ->all();
    expect($registry['legacy-expiry'] ?? null)->toBe('expiry_writeoff')
        ->and($registry['legacy-resolution-movement'] ?? null)->toBe('shortage_resolution')
        ->and($registry['legacy-waste'] ?? null)->toBe('movement')
        ->and($registry['legacy-receipt'] ?? null)->toBe('receipt')
        ->and($registry[$deduction->idempotency_key] ?? null)->toBe('serve_deduction')
        // External legacy serve: keys are not backfilled: they
        // can never replay (reserved prefix) and must not block
        // a future internal serve deduction claiming its key.
        ->and(array_key_exists('serve:order-item:999999', $registry))->toBeFalse()
        ->and(array_key_exists('serve:legacy-resolution', $registry))->toBeFalse()
        ->and(array_key_exists('serve:legacy-movement', $registry))->toBeFalse()
        ->and(collect(array_keys($registry))->filter(fn ($key) => str_starts_with($key, 'serve:'))->values()->all())
        ->toBe([$deduction->idempotency_key]);

    // The backfilled expiry classification keeps the original
    // write-off replayable under its own action.
    $replay = app(StockActions::class)->writeOffExpiredBatch($manager, $expiredBatch->fresh(), [
        'idempotency_key' => 'legacy-expiry',
    ]);
    expect($replay->id)->toBe($expiryMovement->id);
});

test('migration 000029 rolls back and reapplies on this database', function () {
    $migration = require database_path('migrations/2026_12_29_000029_stock_waste_shortage_resolution.php');
    $migration->down();
    expect(Schema::hasColumn('stock_movements', 'idempotency_key'))->toBeFalse()
        ->and(Schema::hasColumn('stock_shortages', 'resolution_mode'))->toBeFalse();
    $migration->up();
    expect(Schema::hasColumn('stock_movements', 'idempotency_key'))->toBeTrue()
        ->and(Schema::hasColumn('stock_shortages', 'resolution_mode'))->toBeTrue();
});
