<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Actions\StockActions;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockMovement;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function countIngredient($manager, string $name = 'Rice')
{
    return app(RecipeActions::class)->createIngredient($manager, ['name_en' => $name, 'canonical_unit' => 'g']);
}

function countOpen($actor, $branch, array $ingredientIds, array $extra = [])
{
    return app(StockActions::class)->openStockCount($actor, $branch, $ingredientIds, array_merge([
        'idempotency_key' => 'count-open:'.Str::uuid(),
    ], $extra));
}

function countSubmit($actor, $count, array $counted, array $extra = [])
{
    return app(StockActions::class)->submitStockCount($actor, $count, $counted, array_merge([
        'idempotency_key' => 'count-submit:'.Str::uuid(),
    ], $extra));
}

function countApprove($actor, $count, array $extra = [])
{
    return app(StockActions::class)->approveStockCount($actor, $count, array_merge([
        'idempotency_key' => 'count-approve:'.Str::uuid(),
    ], $extra));
}

test('count lifecycle: snapshot, submit variance, approve posts FEFO count_variance once, ledger reconciles', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = countIngredient($manager);
    $later = stockReceive($manager, $branch, $rice, 1_000_000, 20_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addWeek()->toDateString()]);
    $soon = stockReceive($manager, $branch, $rice, 1_000_000, 10_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addDay()->toDateString()]);

    $count = countOpen($cashier, $branch, [$rice->id], ['idempotency_key' => 'count-1-open']);
    $replay = countOpen($cashier, $branch, [$rice->id], ['idempotency_key' => 'count-1-open']);
    expect($replay->id)->toBe($count->id)
        ->and($count->status)->toBe('open')
        ->and($count->lines->sole()->expected_milli)->toBe(2_000_000);

    // One in-flight count per branch+ingredient.
    expect(fn () => countOpen($manager, $branch, [$rice->id]))->toThrow(ValidationException::class);
    expect(StockCount::query()->count())->toBe(1);

    $submitted = countSubmit($cashier, $count, [$rice->id => 800_000], ['idempotency_key' => 'count-1-submit']);
    $line = $submitted->lines->sole();
    expect($submitted->status)->toBe('submitted')
        ->and($line->counted_milli)->toBe(800_000)
        ->and($line->expected_at_submit_milli)->toBe(2_000_000)
        ->and($line->variance_milli)->toBe(-1_200_000);
    // Exact submit replay; different counted under same key conflicts.
    expect(countSubmit($cashier, $count, [$rice->id => 800_000], ['idempotency_key' => 'count-1-submit'])->id)->toBe($count->id);
    expect(fn () => countSubmit($cashier, $count, [$rice->id => 700_000], ['idempotency_key' => 'count-1-submit']))
        ->toThrow(ValidationException::class);

    // Cashier cannot approve; nothing changes.
    expect(fn () => countApprove($cashier, $count))->toThrow(AuthorizationException::class);
    expect($count->fresh()->status)->toBe('submitted')
        ->and(StockMovement::query()->where('type', 'count_variance')->count())->toBe(0);

    $approved = countApprove($manager, $count, ['idempotency_key' => 'count-1-approve']);
    $again = countApprove($manager, $count, ['idempotency_key' => 'count-1-approve']);
    $movements = StockMovement::query()->where('type', 'count_variance')->orderBy('id')->get();
    expect($approved->status)->toBe('approved')
        ->and($again->id)->toBe($count->id)
        ->and($movements->pluck('batch_id')->all())->toBe([$soon->id, $later->id])
        ->and($movements->pluck('quantity_milli')->all())->toBe([-1_000_000, -200_000])
        ->and($movements->pluck('cost_paisa')->all())->toBe([-10_000, -4_000])
        ->and($soon->fresh()->remaining_milli)->toBe(0)
        ->and($later->fresh()->remaining_milli)->toBe(800_000)
        ->and((int) StockMovement::query()->where('batch_id', $later->id)->sum('quantity_milli'))->toBe(800_000);

    // Guard freed after approval: a new count can open.
    expect(countOpen($cashier, $branch, [$rice->id])->status)->toBe('open');
});

test('movements after the snapshot reconcile at submission and approval; trading never blocks', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = countIngredient($manager);
    $batch = stockReceive($manager, $branch, $rice, 1_000_000, 10_000);

    $count = countOpen($cashier, $branch, [$rice->id]);
    // Waste after snapshot, before counting is submitted.
    app(StockActions::class)->recordMovement($cashier, $branch, $rice, [
        'type' => 'waste', 'quantity_milli' => 200_000, 'reason' => 'dropped',
        'idempotency_key' => 'count-waste-1',
    ]);
    // Physical counted 750g against expected-at-submit 800g.
    $submitted = countSubmit($cashier, $count, [$rice->id => 750_000]);
    expect($submitted->lines->sole()->expected_at_submit_milli)->toBe(800_000)
        ->and($submitted->lines->sole()->variance_milli)->toBe(-50_000);

    // More trading after submission: waste another 100g. The
    // approval adjustment stays the observed -50g, landing the
    // system on the physical 650g — not double-counting the
    // intervening waste.
    app(StockActions::class)->recordMovement($cashier, $branch, $rice, [
        'type' => 'waste', 'quantity_milli' => 100_000, 'reason' => 'dropped',
        'idempotency_key' => 'count-waste-2',
    ]);
    countApprove($manager, $count);
    expect($batch->fresh()->remaining_milli)->toBe(650_000)
        ->and((int) StockMovement::query()->where('type', 'count_variance')->sum('quantity_milli'))->toBe(-50_000)
        ->and($count->fresh()->lines->sole()->expected_at_approval_milli)->toBe(700_000);
});

test('positive variance creates a batch at weighted-average cost and reconciles', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = countIngredient($manager);
    stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    stockReceive($manager, $branch, $rice, 1_000_000, 30_000);

    $count = countOpen($cashier, $branch, [$rice->id]);
    countSubmit($cashier, $count, [$rice->id => 2_200_000]);
    countApprove($manager, $count);

    // WAC of remaining: 40,000 paisa / 2,000g; +200g = 4,000.
    $created = StockBatch::query()->where('source_type', 'count_variance')->sole();
    expect($created->quantity_milli)->toBe(200_000)
        ->and($created->remaining_milli)->toBe(200_000)
        ->and($created->batch_value_paisa)->toBe(4_000)
        ->and((int) StockMovement::query()->where('batch_id', $created->id)->sum('quantity_milli'))->toBe(200_000)
        ->and((int) StockBatch::query()->sum('remaining_milli'))->toBe(2_200_000);
});

test('separation: counter cannot approve own count over the review trigger, another manager can', function () {
    [$tenant, $branch, , $manager] = stockWorld();
    $owner = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'owner']);
    $rice = countIngredient($manager);
    // 1,000g worth ৳2,000; counted 0 => variance ৳2,000 > ৳1,000.
    stockReceive($manager, $branch, $rice, 1_000_000, 200_000);

    $count = countOpen($manager, $branch, [$rice->id]);
    countSubmit($manager, $count, [$rice->id => 0]);
    expect(fn () => countApprove($manager, $count))->toThrow(AuthorizationException::class);
    expect($count->fresh()->status)->toBe('submitted')
        ->and(StockMovement::query()->where('type', 'count_variance')->count())->toBe(0);

    countApprove($owner, $count);
    expect($count->fresh()->status)->toBe('approved');

    // Small variance: manager may approve their own count.
    stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    $small = countOpen($manager, $branch, [$rice->id]);
    countSubmit($manager, $small, [$rice->id => 990_000]);
    countApprove($manager, $small);
    expect($small->fresh()->status)->toBe('approved');
});

test('approval recompute crossing the trigger returns for re-review once, posting nothing', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = countIngredient($manager);
    // Cheap bulk + small expensive batch expiring soon (FEFO first).
    stockReceive($manager, $branch, $rice, 10_000_000, 6_000_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addMonth()->toDateString()]);
    stockReceive($manager, $branch, $rice, 100_000, 200_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addDay()->toDateString()]);

    $count = countOpen($cashier, $branch, [$rice->id]);
    // Variance -100g: WAC snapshot ~৳614 (under trigger), but
    // FEFO approval consumes the expensive batch: ৳2,000 actual.
    $submitted = countSubmit($cashier, $count, [$rice->id => 10_000_000]);
    expect(abs($submitted->lines->sole()->variance_value_paisa))->toBeLessThan(100_000);

    expect(fn () => countApprove($manager, $count))->toThrow(ValidationException::class);
    expect($count->fresh()->status)->toBe('submitted')
        ->and(StockMovement::query()->where('type', 'count_variance')->count())->toBe(0);

    // Re-review done: second approval posts exactly once.
    countApprove($manager, $count);
    expect($count->fresh()->status)->toBe('approved')
        ->and((int) StockMovement::query()->where('type', 'count_variance')->sum('cost_paisa'))->toBe(-200_000)
        ->and((int) StockBatch::query()->sum('remaining_milli'))->toBe(10_000_000);
});

test('reject frees the guard; waiter and cross-branch actors are denied unchanged', function () {
    [$tenant, $branch, , $manager, $cashier] = stockWorld();
    $waiter = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'waiter']);
    $otherBranch = $tenant->branches()->create(['name' => 'Second', 'slug' => 'second', 'is_active' => true]);
    $assignedElsewhere = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'manager', 'branch_id' => $otherBranch->id,
    ]);
    $rice = countIngredient($manager);
    stockReceive($manager, $branch, $rice, 1_000_000, 10_000);

    expect(fn () => countOpen($waiter, $branch, [$rice->id]))->toThrow(AuthorizationException::class)
        ->and(fn () => countOpen($assignedElsewhere, $branch, [$rice->id]))->toThrow(AuthorizationException::class);
    expect(StockCount::query()->count())->toBe(0);

    $count = countOpen($cashier, $branch, [$rice->id]);
    countSubmit($cashier, $count, [$rice->id => 900_000]);
    $rejected = app(StockActions::class)->rejectStockCount($manager, $count, [
        'idempotency_key' => 'count-reject-1', 'reason' => 'recount required',
    ]);
    expect($rejected->status)->toBe('rejected')
        ->and(StockMovement::query()->where('type', 'count_variance')->count())->toBe(0)
        ->and(countOpen($cashier, $branch, [$rice->id])->status)->toBe('open');
});

test('expired stock is physical: expected includes it and negative variance consumes it first', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = countIngredient($manager);
    $expired = StockBatch::create([
        'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
        'received_at' => now()->subDays(5), 'expiry_date' => Carbon::now('Asia/Dhaka')->subDay()->toDateString(),
        'quantity_milli' => 400_000, 'remaining_milli' => 400_000, 'allocated_milli' => 0,
        'unit_cost_micro' => 10_000_000, 'batch_value_paisa' => 4_000, 'allocated_value_paisa' => 0,
        'status' => 'expired', 'source_type' => 'opening',
    ]);
    StockMovement::create([
        'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
        'batch_id' => $expired->id, 'type' => 'receipt', 'quantity_milli' => 400_000,
        'cost_paisa' => 4_000, 'reference_type' => 'stock_batch', 'reference_id' => $expired->id,
        'business_date' => Carbon::now('Asia/Dhaka')->subDays(5)->toDateString(), 'created_at' => now()->subDays(5),
    ]);
    $fresh = stockReceive($manager, $branch, $rice, 600_000, 6_000);

    $count = countOpen($cashier, $branch, [$rice->id]);
    expect($count->lines->sole()->expected_milli)->toBe(1_000_000);
    // Expired stock is gone from the shelf; only fresh counted.
    countSubmit($cashier, $count, [$rice->id => 600_000]);
    countApprove($manager, $count);

    expect($expired->fresh()->remaining_milli)->toBe(0)
        ->and($fresh->fresh()->remaining_milli)->toBe(600_000)
        ->and(StockMovement::query()->where('type', 'count_variance')->sole()->batch_id)->toBe($expired->id);
});

test('stock consumed after a zero count does not drive approval negative', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = countIngredient($manager);
    $batch = stockReceive($manager, $branch, $rice, 1_000_000, 10_000);

    $count = countOpen($cashier, $branch, [$rice->id]);
    countSubmit($cashier, $count, [$rice->id => 0]);
    // The whole system quantity is wasted after submission;
    // physical and system both reach zero, so approval needs
    // no further adjustment instead of an impossible -1,000g.
    app(StockActions::class)->recordMovement($manager, $branch, $rice, [
        'type' => 'waste', 'quantity_milli' => 1_000_000, 'reason' => 'dropped',
        'idempotency_key' => 'count-zero-waste',
    ]);
    countApprove($manager, $count);
    expect($count->fresh()->status)->toBe('approved')
        ->and($batch->fresh()->remaining_milli)->toBe(0)
        ->and(StockMovement::query()->where('type', 'count_variance')->count())->toBe(0);
});

test('multi-ingredient count snapshots and adjusts each line; incomplete submit rejected', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = countIngredient($manager);
    $egg = countIngredient($manager, 'Egg');
    stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    stockReceive($manager, $branch, $egg, 500_000, 5_000);

    $count = countOpen($cashier, $branch, [$egg->id, $rice->id]);
    expect($count->lines)->toHaveCount(2);
    expect(fn () => countSubmit($cashier, $count, [$rice->id => 900_000]))->toThrow(ValidationException::class)
        ->and(fn () => countSubmit($cashier, $count, [$rice->id => -1, $egg->id => 500_000]))->toThrow(ValidationException::class);
    expect($count->fresh()->status)->toBe('open');

    countSubmit($cashier, $count, [$rice->id => 900_000, $egg->id => 550_000]);
    countApprove($manager, $count);
    expect((int) StockBatch::query()->where('ingredient_id', $rice->id)->sum('remaining_milli'))->toBe(900_000)
        ->and((int) StockBatch::query()->where('ingredient_id', $egg->id)->sum('remaining_milli'))->toBe(550_000);
});
