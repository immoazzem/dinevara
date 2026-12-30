<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Actions\StockActions;
use App\Modules\Inventory\Models\StockAlert;
use App\Modules\Inventory\Models\StockAllocation;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockDeduction;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockShortage;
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

    // Re-review done: acknowledged approval posts exactly once.
    countApprove($manager, $count, [
        'rereview_snapshot_hash' => $count->fresh()->rereview_snapshot_hash,
    ]);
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

test('re-review cannot be bypassed by retrying approval without acknowledging the pinned figures', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = countIngredient($manager);
    stockReceive($manager, $branch, $rice, 10_000_000, 6_000_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addMonth()->toDateString()]);
    stockReceive($manager, $branch, $rice, 100_000, 200_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addDay()->toDateString()]);
    $count = countOpen($cashier, $branch, [$rice->id]);
    countSubmit($cashier, $count, [$rice->id => 10_000_000]);

    // First attempt returns for re-review, pinning the figures.
    expect(fn () => countApprove($manager, $count, ['idempotency_key' => 'rereview-approve-1']))
        ->toThrow(ValidationException::class);
    $pinned = $count->fresh()->rereview_snapshot_hash;
    expect($pinned)->not->toBeNull()
        ->and($count->fresh()->status)->toBe('submitted');

    // An automatic retry of the same attempt (same key) gets
    // the same re-review outcome, never an approval: the
    // approver has not seen the pinned figures yet.
    expect(fn () => countApprove($manager, $count, ['idempotency_key' => 'rereview-approve-1']))
        ->toThrow(ValidationException::class);
    // A fresh attempt that does not acknowledge the pinned
    // figures is also returned, as is a wrong acknowledgement.
    expect(fn () => countApprove($manager, $count, ['idempotency_key' => 'rereview-approve-2']))
        ->toThrow(ValidationException::class)
        ->and(fn () => countApprove($manager, $count, [
            'idempotency_key' => 'rereview-approve-3',
            'rereview_snapshot_hash' => str_repeat('0', 64),
        ]))->toThrow(ValidationException::class);
    expect($count->fresh()->status)->toBe('submitted')
        ->and(StockMovement::query()->where('type', 'count_variance')->count())->toBe(0);

    // Deliberate re-approval: new key + acknowledgement of the
    // exact pinned figures posts exactly once.
    countApprove($manager, $count, [
        'idempotency_key' => 'rereview-approve-4',
        'rereview_snapshot_hash' => $pinned,
    ]);
    expect($count->fresh()->status)->toBe('approved')
        ->and((int) StockMovement::query()->where('type', 'count_variance')->sum('cost_paisa'))->toBe(-200_000);
});

test('positive variance with no cost basis keeps unknown-cost provenance, never becomes known zero', function () {
    [$tenant, $branch, , $manager] = stockWorld();
    $owner = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'owner']);
    $rice = countIngredient($manager);

    // No batches at all: counted stock has no cost basis.
    $count = countOpen($manager, $branch, [$rice->id]);
    $submitted = countSubmit($manager, $count, [$rice->id => 500_000]);
    expect($submitted->lines->sole()->variance_value_paisa)->toBeNull();
    // Unknown value forces the review trigger: counter cannot
    // approve own count, owner can.
    expect(fn () => countApprove($manager, $count))->toThrow(AuthorizationException::class);
    countApprove($owner, $count);

    $created = StockBatch::query()->where('source_id', $count->id)->sole();
    expect($created->source_type)->toBe('count_variance_unknown_cost')
        ->and($created->batch_value_paisa)->toBe(0)
        ->and($count->fresh()->lines->sole()->adjustment_value_paisa)->toBeNull()
        ->and(StockMovement::query()->where('type', 'count_variance')->sole()->cost_paisa)->toBeNull();

    // The unknown-cost batch must not become a zero cost basis:
    // a further positive variance is still unknown-valued and
    // still triggers separation, instead of valuing at zero.
    $second = countOpen($manager, $branch, [$rice->id]);
    $secondSubmitted = countSubmit($manager, $second, [$rice->id => 600_000]);
    expect($secondSubmitted->lines->sole()->variance_value_paisa)->toBeNull()
        ->and($secondSubmitted->lines->sole()->counted_value_paisa)->toBeNull();
    expect(fn () => countApprove($manager, $second))->toThrow(AuthorizationException::class);
    countApprove($owner, $second);
    expect(StockBatch::query()->where('source_type', 'count_variance_unknown_cost')->count())->toBe(2);

    // Once a known-cost batch exists, WAC comes from known
    // batches only — unknown quantity does not dilute it.
    stockReceive($manager, $branch, $rice, 1_000_000, 10_000);
    $third = countOpen($manager, $branch, [$rice->id]);
    $thirdSubmitted = countSubmit($manager, $third, [$rice->id => 1_800_000]);
    // Physical 1,600g, variance +200g at known WAC 10,000/1,000g.
    expect($thirdSubmitted->lines->sole()->variance_value_paisa)->toBe(2_000);
});

test('expiry crossing during a count is recorded at approval, not masked by positive variance', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = countIngredient($manager);
    $batch = stockReceive($manager, $branch, $rice, 600_000, 6_000, [
        'expires_at' => now()->addDay()->toIso8601String(),
    ]);
    app(StockActions::class)->setReorderPoint($manager, $branch, $rice, 500_000);

    $count = countOpen($cashier, $branch, [$rice->id]);
    countSubmit($cashier, $count, [$rice->id => 1_200_000]);
    // The batch expires by the clock alone while the count is
    // in flight; no sweep or movement evaluates the crossing.
    $batch->forceFill(['expires_at' => now()->subMinute()])->save();
    expect(StockAlert::query()->count())->toBe(0);

    // Approval creates +600g, restoring availability above the
    // point — but the crossing below it must be recorded first.
    countApprove($manager, $count);
    $alert = StockAlert::query()->sole();
    expect($alert->status)->toBe('closed')
        ->and($alert->opened_available_milli)->toBe(0)
        ->and($alert->closed_available_milli)->toBe(600_000);
});

test('FEFO consumes expired batch first even when expiry dates tie, and earliest expires_at first', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = countIngredient($manager);
    $sameDate = Carbon::now('Asia/Dhaka')->addDay()->toDateString();
    // Fresh batch received first, same expiry_date.
    $fresh = stockReceive($manager, $branch, $rice, 500_000, 5_000, ['expiry_date' => $sameDate]);
    // Batch with the same expiry_date but already expired by
    // its expires_at instant, received later.
    $expired = StockBatch::create([
        'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
        'received_at' => now(), 'expiry_date' => $sameDate, 'expires_at' => now()->subHour(),
        'quantity_milli' => 500_000, 'remaining_milli' => 500_000, 'allocated_milli' => 0,
        'unit_cost_micro' => 10_000_000, 'batch_value_paisa' => 5_000, 'allocated_value_paisa' => 0,
        'status' => 'expired', 'source_type' => 'opening',
    ]);
    StockMovement::create([
        'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
        'batch_id' => $expired->id, 'type' => 'receipt', 'quantity_milli' => 500_000,
        'cost_paisa' => 5_000, 'reference_type' => 'stock_batch', 'reference_id' => $expired->id,
        'business_date' => Carbon::now('Asia/Dhaka')->toDateString(), 'created_at' => now(),
    ]);

    $count = countOpen($cashier, $branch, [$rice->id]);
    countSubmit($cashier, $count, [$rice->id => 600_000]);
    countApprove($manager, $count);
    // Negative variance 400g comes off the expired batch first.
    expect($expired->fresh()->remaining_milli)->toBe(100_000)
        ->and($fresh->fresh()->remaining_milli)->toBe(500_000);

    // Allocatable FEFO: same expiry_date, earlier expires_at
    // instant is consumed before a later-received tie-break.
    $egg = countIngredient($manager, 'Egg');
    $laterInstant = stockReceive($manager, $branch, $egg, 500_000, 5_000, ['expiry_date' => $sameDate]);
    $earlierInstant = stockReceive($manager, $branch, $egg, 500_000, 5_000, [
        'expiry_date' => $sameDate,
        'expires_at' => now()->addHours(2)->toIso8601String(),
    ]);
    app(StockActions::class)->recordMovement($cashier, $branch, $egg, [
        'type' => 'waste', 'quantity_milli' => 400_000, 'reason' => 'dropped',
        'idempotency_key' => 'fefo-instant-waste',
    ]);
    expect($earlierInstant->fresh()->remaining_milli)->toBe(100_000)
        ->and($laterInstant->fresh()->remaining_milli)->toBe(500_000);
});

test('re-review outcome persists for its key even after the trigger drops', function () {
    [, $branch, , $manager, $cashier] = stockWorld();
    $rice = countIngredient($manager);
    stockReceive($manager, $branch, $rice, 10_000_000, 6_000_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addMonth()->toDateString()]);
    stockReceive($manager, $branch, $rice, 100_000, 200_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addDay()->toDateString()]);
    $count = countOpen($cashier, $branch, [$rice->id]);
    countSubmit($cashier, $count, [$rice->id => 10_000_000]);
    expect(fn () => countApprove($manager, $count, ['idempotency_key' => 'rereview-drop-1']))
        ->toThrow(ValidationException::class);

    // Waste most of the expensive batch: recomputed adjustment
    // is now only -10g of it (BDT 200), below the trigger.
    app(StockActions::class)->recordMovement($manager, $branch, $rice, [
        'type' => 'waste', 'quantity_milli' => 90_000, 'reason' => 'dropped',
        'idempotency_key' => 'rereview-drop-waste',
    ]);

    // Same-key retry replays the persisted re-review outcome;
    // it must not turn into an approval just because the
    // trigger dropped. A fresh attempt may approve.
    expect(fn () => countApprove($manager, $count, ['idempotency_key' => 'rereview-drop-1']))
        ->toThrow(ValidationException::class);
    expect($count->fresh()->status)->toBe('submitted')
        ->and(StockMovement::query()->where('type', 'count_variance')->count())->toBe(0);
    countApprove($manager, $count, ['idempotency_key' => 'rereview-drop-2']);
    expect($count->fresh()->status)->toBe('approved');
});

test('unknown-cost stock stays unknown through serve, waste, expiry write-off and shortage allocation', function () {
    [$tenant, $branch, $product, $manager, $cashier] = stockWorld();
    $owner = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'owner']);
    $unknown = function ($ingredient, int $qty, array $extra = []) use ($manager, $branch) {
        return StockBatch::create(array_merge([
            'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id,
            'ingredient_id' => $ingredient->id, 'received_at' => now(),
            'quantity_milli' => $qty, 'remaining_milli' => $qty, 'allocated_milli' => 0,
            'unit_cost_micro' => 0, 'batch_value_paisa' => 0, 'allocated_value_paisa' => 0,
            'status' => 'active', 'source_type' => 'count_variance_unknown_cost',
        ], $extra));
    };

    // Serve deduction: allocation, movement and total are null.
    $rice = countIngredient($manager);
    $unknown($rice, 500_000);
    stockRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 400_000]]);
    stockServe($branch, $product);
    expect(StockAllocation::query()->sole()->cost_paisa)->toBeNull()
        ->and(StockMovement::query()->where('type', 'deduction')->sole()->cost_paisa)->toBeNull()
        ->and(StockDeduction::query()->sole()->total_cost_paisa)->toBeNull();

    // Waste: unknown value cannot pass a value threshold, so
    // cashier/manager are denied unchanged; owner may, at null.
    foreach ([$cashier, $manager] as $actor) {
        expect(fn () => app(StockActions::class)->recordMovement($actor, $branch, $rice, [
            'type' => 'waste', 'quantity_milli' => 100_000, 'reason' => 'dropped',
            'idempotency_key' => 'unknown-waste-'.$actor->id,
        ]))->toThrow(AuthorizationException::class);
    }
    $waste = app(StockActions::class)->recordMovement($owner, $branch, $rice, [
        'type' => 'waste', 'quantity_milli' => 100_000, 'reason' => 'dropped',
        'idempotency_key' => 'unknown-waste-owner',
    ]);
    expect($waste->sole()->cost_paisa)->toBeNull();

    // Expiry write-off: same authority, null cost.
    $egg = countIngredient($manager, 'Egg');
    $expired = $unknown($egg, 100_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->subDay()->toDateString(), 'status' => 'expired']);
    expect(fn () => app(StockActions::class)->writeOffExpiredBatch($manager, $expired, ['idempotency_key' => 'unknown-exp-1']))
        ->toThrow(AuthorizationException::class);
    $writeOff = app(StockActions::class)->writeOffExpiredBatch($owner, $expired, ['idempotency_key' => 'unknown-exp-2']);
    expect($writeOff->cost_paisa)->toBeNull()
        ->and($expired->fresh()->remaining_milli)->toBe(0);

    // Shortage allocate-resolution from unknown stock.
    $flour = countIngredient($manager, 'Flour');
    stockRecipe($manager, $product, [['ingredient_id' => $flour->id, 'quantity_milli' => 300_000]]);
    stockServe($branch, $product);
    $shortage = StockShortage::query()->sole();
    $unknown($flour, 300_000);
    app(StockActions::class)->resolveShortage($manager, $shortage, [
        'mode' => 'allocate', 'reason' => 'found stock', 'idempotency_key' => 'unknown-res-1',
    ]);
    $deduction = StockDeduction::query()->where('id', $shortage->deduction_id)->sole();
    expect(StockAllocation::query()->where('deduction_id', $deduction->id)->sole()->cost_paisa)->toBeNull()
        ->and(StockMovement::query()->where('type', 'shortage_resolution')->sole()->cost_paisa)->toBeNull()
        ->and($deduction->total_cost_paisa)->toBeNull()
        ->and($deduction->status)->toBe('posted');
});

test('separation-denied outcome persists for its key even after the trigger drops', function () {
    [, $branch, , $manager] = stockWorld();
    $rice = countIngredient($manager);
    stockReceive($manager, $branch, $rice, 10_000_000, 6_000_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addMonth()->toDateString()]);
    stockReceive($manager, $branch, $rice, 100_000, 200_000, ['expiry_date' => Carbon::now('Asia/Dhaka')->addDay()->toDateString()]);
    // The manager counts and submits, so separation denies
    // their own approval while the variance crosses the trigger.
    $count = countOpen($manager, $branch, [$rice->id]);
    countSubmit($manager, $count, [$rice->id => 10_000_000]);
    expect(fn () => countApprove($manager, $count, ['idempotency_key' => 'denied-drop-1']))
        ->toThrow(AuthorizationException::class);

    // Waste most of the expensive batch: the recomputed
    // adjustment value falls below the trigger.
    app(StockActions::class)->recordMovement($manager, $branch, $rice, [
        'type' => 'waste', 'quantity_milli' => 90_000, 'reason' => 'dropped',
        'idempotency_key' => 'denied-drop-waste',
    ]);

    // Same-key retry replays the persisted denied outcome; it
    // must not turn into an approval just because the trigger
    // dropped. A fresh attempt may approve, and even then the
    // denied key still replays its own outcome.
    expect(fn () => countApprove($manager, $count, ['idempotency_key' => 'denied-drop-1']))
        ->toThrow(AuthorizationException::class);
    expect($count->fresh()->status)->toBe('submitted')
        ->and(StockMovement::query()->where('type', 'count_variance')->count())->toBe(0);
    countApprove($manager, $count, ['idempotency_key' => 'denied-drop-2']);
    expect($count->fresh()->status)->toBe('approved');
    expect(fn () => countApprove($manager, $count, ['idempotency_key' => 'denied-drop-1']))
        ->toThrow(AuthorizationException::class);
});
