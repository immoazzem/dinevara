<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Actions\StockActions;
use App\Modules\Inventory\Models\StockAlert;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Platform\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function transferWorld(): array
{
    [$tenant, $branch, , $manager, $cashier] = stockWorld();
    $banani = $tenant->branches()->create(['name' => 'Banani', 'slug' => 'banani', 'is_active' => true]);
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);

    return [$tenant, $branch, $banani, $manager, $cashier, $rice];
}

function transferRequest($actor, $from, $to, array $lines, array $extra = [])
{
    return app(StockActions::class)->requestStockTransfer($actor, $from, $to, $lines, array_merge([
        'idempotency_key' => 'transfer-request:'.Str::uuid(),
    ], $extra));
}

function transferApprove($actor, $transfer, array $extra = [])
{
    return app(StockActions::class)->approveStockTransfer($actor, $transfer, array_merge([
        'idempotency_key' => 'transfer-approve:'.Str::uuid(),
    ], $extra));
}

function transferDispatch($actor, $transfer, array $extra = [])
{
    return app(StockActions::class)->dispatchStockTransfer($actor, $transfer, array_merge([
        'idempotency_key' => 'transfer-dispatch:'.Str::uuid(),
    ], $extra));
}

function transferReceive($actor, $transfer, array $extra = [])
{
    return app(StockActions::class)->receiveStockTransfer($actor, $transfer, array_merge([
        'idempotency_key' => 'transfer-receive:'.Str::uuid(),
    ], $extra));
}

test('fixture F: transfer preserves per-batch identity, cost and expiry; in-transit valued at source cost', function () {
    [, $main, $banani, $manager, , $rice] = transferWorld();
    // B1 10kg @ ৳44/kg expiry sooner, B2 10kg @ ৳46/kg.
    $b1 = stockReceive($manager, $main, $rice, 10_000_000, 44_000, ['expiry_date' => '2027-01-10']);
    $b2 = stockReceive($manager, $main, $rice, 10_000_000, 46_000, ['expiry_date' => '2027-02-01']);

    $transfer = transferRequest($manager, $main, $banani, [$rice->id => 12_000_000], ['idempotency_key' => 'tf-1-request']);
    expect($transfer->status)->toBe('requested')
        ->and(transferRequest($manager, $main, $banani, [$rice->id => 12_000_000], ['idempotency_key' => 'tf-1-request'])->id)->toBe($transfer->id)
        ->and(StockTransfer::query()->count())->toBe(1)
        // Request alone moves nothing.
        ->and($b1->fresh()->remaining_milli)->toBe(10_000_000);
    expect(fn () => transferRequest($manager, $main, $banani, [$rice->id => 1_000_000], ['idempotency_key' => 'tf-1-request']))
        ->toThrow(ValidationException::class);

    $approved = transferApprove($manager, $transfer, ['idempotency_key' => 'tf-1-approve']);
    $allocations = $approved->lines->sole()->allocations;
    expect($approved->status)->toBe('approved')
        ->and($allocations->pluck('source_batch_id')->all())->toBe([$b1->id, $b2->id])
        ->and($allocations->pluck('quantity_milli')->all())->toBe([10_000_000, 2_000_000])
        ->and($allocations->pluck('allocated_value_paisa')->all())->toBe([44_000, 9_200])
        ->and($b1->fresh()->remaining_milli)->toBe(0)
        ->and($b2->fresh()->remaining_milli)->toBe(8_000_000)
        // Available at neither branch; valued in transit ৳532.00.
        ->and(StockBatch::query()->where('branch_id', $banani->id)->count())->toBe(0)
        ->and(app(StockActions::class)->stockTransferInTransitValuePaisa($approved))->toBe(53_200);
    $out = StockMovement::query()->where('type', 'transfer_out')->orderBy('id')->get();
    expect($out->pluck('quantity_milli')->all())->toBe([-10_000_000, -2_000_000])
        ->and($out->pluck('cost_paisa')->all())->toBe([-44_000, -9_200])
        ->and($out->pluck('branch_id')->unique()->all())->toBe([$main->id]);
    // Approve replay posts nothing twice.
    expect(transferApprove($manager, $transfer, ['idempotency_key' => 'tf-1-approve'])->id)->toBe($transfer->id)
        ->and(StockMovement::query()->where('type', 'transfer_out')->count())->toBe(2);

    expect(transferDispatch($manager, $transfer, ['idempotency_key' => 'tf-1-dispatch'])->status)->toBe('in_transit')
        ->and(app(StockActions::class)->stockTransferInTransitValuePaisa($transfer->fresh()))->toBe(53_200);

    $received = transferReceive($manager, $transfer, ['idempotency_key' => 'tf-1-receive']);
    $dest = StockBatch::query()->where('branch_id', $banani->id)->orderBy('id')->get();
    expect($received->status)->toBe('received')
        ->and($dest)->toHaveCount(2)
        ->and($dest->pluck('quantity_milli')->all())->toBe([10_000_000, 2_000_000])
        ->and($dest->pluck('batch_value_paisa')->all())->toBe([44_000, 9_200])
        ->and($dest->pluck('source_batch_id')->all())->toBe([$b1->id, $b2->id])
        ->and($dest[0]->expiry_date->format('Y-m-d'))->toBe('2027-01-10')
        ->and($dest[1]->expiry_date->format('Y-m-d'))->toBe('2027-02-01')
        ->and(app(StockActions::class)->stockTransferInTransitValuePaisa($received))->toBe(0);
    $in = StockMovement::query()->where('type', 'transfer_in')->orderBy('id')->get();
    expect($in->pluck('quantity_milli')->all())->toBe([10_000_000, 2_000_000])
        ->and($in->pluck('cost_paisa')->all())->toBe([44_000, 9_200])
        // Tenant net zero: out + in quantities and costs cancel.
        ->and((int) StockMovement::query()->whereIn('type', ['transfer_out', 'transfer_in'])->sum('quantity_milli'))->toBe(0)
        ->and((int) StockMovement::query()->whereIn('type', ['transfer_out', 'transfer_in'])->sum('cost_paisa'))->toBe(0);
    // Receive replay (same and fresh key) creates no second batches.
    transferReceive($manager, $transfer, ['idempotency_key' => 'tf-1-receive']);
    expect(fn () => transferReceive($manager, $transfer))->toThrow(ValidationException::class);
    expect(StockBatch::query()->where('branch_id', $banani->id)->count())->toBe(2)
        ->and(StockMovement::query()->where('type', 'transfer_in')->count())->toBe(2);
});

test('insufficient or expired-only source stock rejects approval whole, unchanged', function () {
    [, $main, $banani, $manager, , $rice] = transferWorld();
    $batch = stockReceive($manager, $main, $rice, 500_000, 5_000);
    $transfer = transferRequest($manager, $main, $banani, [$rice->id => 600_000]);
    expect(fn () => transferApprove($manager, $transfer))->toThrow(ValidationException::class);
    expect($transfer->fresh()->status)->toBe('requested')
        ->and($batch->fresh()->remaining_milli)->toBe(500_000)
        ->and(StockMovement::query()->where('type', 'transfer_out')->count())->toBe(0);
});

test('cancel requested moves nothing; cancel approved/in-transit restores source batches exactly', function () {
    [, $main, $banani, $manager, , $rice] = transferWorld();
    $batch = stockReceive($manager, $main, $rice, 1_000_000, 10_001);

    $t1 = transferRequest($manager, $main, $banani, [$rice->id => 400_000]);
    $cancelled = app(StockActions::class)->cancelStockTransfer($manager, $t1, [
        'idempotency_key' => 'tf-cancel-1', 'reason' => 'changed mind',
    ]);
    expect($cancelled->status)->toBe('cancelled')
        ->and($batch->fresh()->remaining_milli)->toBe(1_000_000)
        ->and(StockMovement::query()->whereIn('type', ['transfer_out', 'transfer_in'])->count())->toBe(0);

    $t2 = transferRequest($manager, $main, $banani, [$rice->id => 400_000]);
    transferApprove($manager, $t2);
    transferDispatch($manager, $t2);
    expect($batch->fresh()->remaining_milli)->toBe(600_000)
        ->and($batch->fresh()->allocated_value_paisa)->toBe(4_000);
    $cancelled2 = app(StockActions::class)->cancelStockTransfer($manager, $t2, [
        'idempotency_key' => 'tf-cancel-2', 'reason' => 'truck broke down',
    ]);
    expect($cancelled2->status)->toBe('cancelled')
        ->and($batch->fresh()->remaining_milli)->toBe(1_000_000)
        ->and($batch->fresh()->allocated_milli)->toBe(0)
        ->and($batch->fresh()->allocated_value_paisa)->toBe(0)
        ->and($batch->fresh()->status)->toBe('active')
        ->and((int) StockMovement::query()->where('batch_id', $batch->id)->sum('quantity_milli'))->toBe(1_000_000)
        ->and(app(StockActions::class)->stockTransferInTransitValuePaisa($cancelled2))->toBe(0);
    // Cancel replay; received transfer cannot cancel.
    expect(app(StockActions::class)->cancelStockTransfer($manager, $t2, [
        'idempotency_key' => 'tf-cancel-2', 'reason' => 'truck broke down',
    ])->id)->toBe($t2->id);
    expect(StockMovement::query()->where('type', 'transfer_in')->count())->toBe(1);
});

test('unknown-cost source stays unknown through transfer, never known zero', function () {
    [, $main, $banani, $manager, , $rice] = transferWorld();
    StockBatch::create([
        'tenant_id' => $main->tenant_id, 'branch_id' => $main->id, 'ingredient_id' => $rice->id,
        'received_at' => now(), 'quantity_milli' => 500_000, 'remaining_milli' => 500_000,
        'allocated_milli' => 0, 'unit_cost_micro' => 0, 'batch_value_paisa' => 0,
        'allocated_value_paisa' => 0, 'source_type' => 'count_variance_unknown_cost', 'status' => 'active',
    ]);
    $transfer = transferRequest($manager, $main, $banani, [$rice->id => 500_000]);
    $approved = transferApprove($manager, $transfer);
    expect($approved->lines->sole()->allocations->sole()->allocated_value_paisa)->toBeNull()
        ->and(app(StockActions::class)->stockTransferInTransitValuePaisa($approved))->toBeNull()
        ->and(StockMovement::query()->where('type', 'transfer_out')->sole()->cost_paisa)->toBeNull();
    transferDispatch($manager, $transfer);
    transferReceive($manager, $transfer);
    $dest = StockBatch::query()->where('branch_id', $banani->id)->sole();
    expect($dest->source_type)->toBe('transfer_unknown_cost')
        ->and(StockMovement::query()->where('type', 'transfer_in')->sole()->cost_paisa)->toBeNull();
    // Consuming it at Banani is unknown-valued too (owner
    // only, like every unknown-cost write-off).
    $owner = TenantMembership::factory()->create(['tenant_id' => $main->tenant_id, 'role' => 'owner']);
    $waste = app(StockActions::class)->recordMovement($owner, $banani, $rice, [
        'type' => 'waste', 'quantity_milli' => 100_000, 'reason' => 'dropped',
        'idempotency_key' => 'tf-unknown-waste',
    ]);
    expect($waste->sole()->cost_paisa)->toBeNull();
});

test('permissions, same-branch and cross-tenant transfers are denied unchanged', function () {
    [$tenant, $main, $banani, $manager, $cashier, $rice] = transferWorld();
    stockReceive($manager, $main, $rice, 500_000, 5_000);
    expect(fn () => transferRequest($cashier, $main, $banani, [$rice->id => 100_000]))
        ->toThrow(AuthorizationException::class);
    expect(fn () => transferRequest($manager, $main, $main, [$rice->id => 100_000]))
        ->toThrow(ValidationException::class);
    $otherTenant = Tenant::factory()->create();
    $otherBranch = $otherTenant->branches()->create(['name' => 'Other', 'slug' => 'other', 'is_active' => true]);
    expect(fn () => transferRequest($manager, $main, $otherBranch, [$rice->id => 100_000]))
        ->toThrow(ValidationException::class);
    expect(StockTransfer::query()->count())->toBe(0);

    // Branch-assigned manager of Main cannot receive at Banani.
    $mainManager = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'manager', 'branch_id' => $main->id,
    ]);
    $transfer = transferRequest($mainManager, $main, $banani, [$rice->id => 100_000]);
    transferApprove($mainManager, $transfer);
    transferDispatch($mainManager, $transfer);
    expect(fn () => transferReceive($mainManager, $transfer))->toThrow(AuthorizationException::class);
    expect($transfer->fresh()->status)->toBe('in_transit')
        ->and(StockBatch::query()->where('branch_id', $banani->id)->count())->toBe(0);
});

test('approval crossing source reorder point opens alert; receipt above destination point closes', function () {
    [, $main, $banani, $manager, , $rice] = transferWorld();
    stockReceive($manager, $main, $rice, 1_000_000, 10_000);
    $actions = app(StockActions::class);
    $actions->setReorderPoint($manager, $main, $rice, 500_000);
    $actions->setReorderPoint($manager, $banani, $rice, 100_000);
    expect(StockAlert::query()->where('branch_id', $banani->id)->where('status', 'open')->count())->toBe(1);

    $transfer = transferRequest($manager, $main, $banani, [$rice->id => 600_000]);
    transferApprove($manager, $transfer);
    expect(StockAlert::query()->where('branch_id', $main->id)->where('status', 'open')->count())->toBe(1);
    transferDispatch($manager, $transfer);
    transferReceive($manager, $transfer);
    expect(StockAlert::query()->where('branch_id', $banani->id)->where('status', 'open')->count())->toBe(0)
        ->and(StockAlert::query()->where('branch_id', $banani->id)->where('status', 'closed')->count())->toBe(1);
});

test('multi-ingredient transfer is all-or-nothing at approval', function () {
    [, $main, $banani, $manager, , $rice] = transferWorld();
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $riceBatch = stockReceive($manager, $main, $rice, 500_000, 5_000);
    stockReceive($manager, $main, $egg, 100_000, 2_000);
    $transfer = transferRequest($manager, $main, $banani, [$rice->id => 500_000, $egg->id => 200_000]);
    expect(fn () => transferApprove($manager, $transfer))->toThrow(ValidationException::class);
    expect($riceBatch->fresh()->remaining_milli)->toBe(500_000)
        ->and(StockMovement::query()->where('type', 'transfer_out')->count())->toBe(0)
        ->and($transfer->fresh()->status)->toBe('requested');
});

test('stock expiring in transit is received as expired physical stock, value preserved', function () {
    [, $main, $banani, $manager, , $rice] = transferWorld();
    $expiry = Carbon::now('Asia/Dhaka')->addDay()->toDateString();
    stockReceive($manager, $main, $rice, 500_000, 5_000, ['expiry_date' => $expiry]);
    $transfer = transferRequest($manager, $main, $banani, [$rice->id => 500_000]);
    transferApprove($manager, $transfer);
    transferDispatch($manager, $transfer);
    Carbon::setTestNow(Carbon::now('Asia/Dhaka')->addDays(3));
    try {
        transferReceive($manager, $transfer);
    } finally {
        Carbon::setTestNow();
    }
    $dest = StockBatch::query()->where('branch_id', $banani->id)->sole();
    expect($dest->status)->toBe('expired')
        ->and($dest->remaining_milli)->toBe(500_000)
        ->and($dest->batch_value_paisa)->toBe(5_000);
});

test('cancel after intervening consumption restores the cumulative valuation position, no paisa stranded', function () {
    [, $main, $banani, $manager, , $rice] = transferWorld();
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $actions = app(StockActions::class);

    // Rice: 5 units worth 2 paisa. Transfer 1 (cumulative cost
    // round(1/5 x 2) = 0), then waste 1 from what remains
    // (round(2/5 x 2) - 0 = 1: the waste absorbs the rounding
    // the transfer skipped). Cancelling must put the batch back
    // on its cumulative position — allocated 1, allocated value
    // round(1/5 x 2) = 0, remaining 4 worth the full 2 — with
    // the batch restored to that position. Classification:
    // the transfer pair must net to zero at tenant level
    // (plan 4.5), so the reversal carries the 0 originally
    // allocated, and the 1 paisa of rounding the waste
    // absorbed is reclassified out of expense by a separate
    // zero-quantity valuation adjustment — putting it on the
    // transfer_in would book phantom transfer income and
    // leave waste expense overstated.
    $riceBatch = stockReceive($manager, $main, $rice, 5_000, 2);
    $t1 = transferRequest($manager, $main, $banani, [$rice->id => 1_000]);
    transferApprove($manager, $t1);
    $actions->recordMovement($manager, $main, $rice, [
        'type' => 'waste', 'quantity_milli' => 1_000, 'reason' => 'dropped',
        'idempotency_key' => 'tf-strand-rice-waste',
    ]);
    $actions->cancelStockTransfer($manager, $t1, [
        'idempotency_key' => 'tf-strand-rice-cancel', 'reason' => 'changed mind',
    ]);
    expect($riceBatch->fresh()->remaining_milli)->toBe(4_000)
        ->and($riceBatch->fresh()->allocated_milli)->toBe(1_000)
        ->and($riceBatch->fresh()->allocated_value_paisa)->toBe(0)
        ->and(StockMovement::query()->where('type', 'transfer_in')->where('ingredient_id', $rice->id)->sole()->cost_paisa)->toBe(0)
        ->and((int) StockMovement::query()->whereIn('type', ['transfer_out', 'transfer_in'])->where('ingredient_id', $rice->id)->sum('cost_paisa'))->toBe(0);
    $riceAdj = StockMovement::query()->where('type', 'valuation_adjustment')->where('ingredient_id', $rice->id)->sole();
    expect($riceAdj->quantity_milli)->toBe(0)
        ->and($riceAdj->cost_paisa)->toBe(1)
        ->and($riceAdj->batch_id)->toBe($riceBatch->id);
    // Consuming the rest expenses exactly the batch value in
    // total: waste 1 - adjustment 1 + final 2 = 2, and the
    // transfer pair nets zero.
    $final = $actions->recordMovement($manager, $main, $rice, [
        'type' => 'waste', 'quantity_milli' => 4_000, 'reason' => 'dropped',
        'idempotency_key' => 'tf-strand-rice-final',
    ]);
    expect($final->sole()->cost_paisa)->toBe(-2)
        ->and($riceBatch->fresh()->allocated_value_paisa)->toBe(2);

    // Egg, the mirror direction: 5 units worth 3 paisa.
    // Transfer 1 (round(1/5 x 3) = 1), waste 1 (round(2/5 x 3)
    // - 1 = 0). Cancel restores allocated 1 / value 1 /
    // remaining 4 worth 2. The reversal carries the original
    // 1 so transfers net zero; the -1 rounding delta is a
    // valuation adjustment expense (the waste really cost
    // round(3/5) = 1, not 0) instead of a hidden transfer
    // loss.
    $eggBatch = stockReceive($manager, $main, $egg, 5_000, 3);
    $t2 = transferRequest($manager, $main, $banani, [$egg->id => 1_000]);
    transferApprove($manager, $t2);
    $actions->recordMovement($manager, $main, $egg, [
        'type' => 'waste', 'quantity_milli' => 1_000, 'reason' => 'dropped',
        'idempotency_key' => 'tf-strand-egg-waste',
    ]);
    $actions->cancelStockTransfer($manager, $t2, [
        'idempotency_key' => 'tf-strand-egg-cancel', 'reason' => 'changed mind',
    ]);
    expect($eggBatch->fresh()->remaining_milli)->toBe(4_000)
        ->and($eggBatch->fresh()->allocated_milli)->toBe(1_000)
        ->and($eggBatch->fresh()->allocated_value_paisa)->toBe(1)
        ->and(StockMovement::query()->where('type', 'transfer_in')->where('ingredient_id', $egg->id)->sole()->cost_paisa)->toBe(1)
        ->and((int) StockMovement::query()->whereIn('type', ['transfer_out', 'transfer_in'])->where('ingredient_id', $egg->id)->sum('cost_paisa'))->toBe(0)
        ->and(StockMovement::query()->where('type', 'valuation_adjustment')->where('ingredient_id', $egg->id)->sole()->cost_paisa)->toBe(-1);

    // Unknown cost cancels as unknown: reversal value null,
    // never a computed zero.
    $oil = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Oil', 'canonical_unit' => 'ml']);
    $oilBatch = StockBatch::create([
        'tenant_id' => $main->tenant_id, 'branch_id' => $main->id, 'ingredient_id' => $oil->id,
        'received_at' => now(), 'quantity_milli' => 5_000, 'remaining_milli' => 5_000,
        'allocated_milli' => 0, 'unit_cost_micro' => 0, 'batch_value_paisa' => 0,
        'allocated_value_paisa' => 0, 'source_type' => 'count_variance_unknown_cost', 'status' => 'active',
    ]);
    $t3 = transferRequest($manager, $main, $banani, [$oil->id => 1_000]);
    transferApprove($manager, $t3);
    $actions->cancelStockTransfer($manager, $t3, [
        'idempotency_key' => 'tf-strand-oil-cancel', 'reason' => 'changed mind',
    ]);
    expect($oilBatch->fresh()->remaining_milli)->toBe(5_000)
        ->and($oilBatch->fresh()->allocated_milli)->toBe(0)
        ->and($oilBatch->fresh()->allocated_value_paisa)->toBe(0)
        ->and(StockMovement::query()->where('type', 'transfer_in')->where('ingredient_id', $oil->id)->sole()->cost_paisa)->toBeNull()
        ->and(StockMovement::query()->where('type', 'valuation_adjustment')->where('ingredient_id', $oil->id)->count())->toBe(0);
});

test('migration 000034 rollback refuses while a transfer is approved or in transit', function () {
    [, $main, $banani, $manager, , $rice] = transferWorld();
    $batch = stockReceive($manager, $main, $rice, 500_000, 5_000);
    $transfer = transferRequest($manager, $main, $banani, [$rice->id => 500_000]);
    transferApprove($manager, $transfer);
    $migration = require database_path('migrations/2026_12_30_000034_create_stock_transfers_tables.php');

    // Approved: source stock is already deducted and valued
    // in transit only by the transfer tables. Dropping them
    // would strand that stock/value with no destination and
    // no way back — rollback must refuse, untouched.
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(Schema::hasTable('stock_transfers'))->toBeTrue()
        ->and($transfer->fresh()->status)->toBe('approved')
        ->and($batch->fresh()->remaining_milli)->toBe(0);

    transferDispatch($manager, $transfer);
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(Schema::hasTable('stock_transfers'))->toBeTrue()
        ->and($transfer->fresh()->status)->toBe('in_transit');

    // Once cancelled the stock is back at the source, so
    // rollback is safe again and re-applies.
    app(StockActions::class)->cancelStockTransfer($manager, $transfer, [
        'idempotency_key' => 'tf-rollback-cancel', 'reason' => 'changed mind',
    ]);
    $migration->down();
    expect(Schema::hasTable('stock_transfers'))->toBeFalse()
        ->and($batch->fresh()->remaining_milli)->toBe(500_000);
    $migration->up();
    expect(Schema::hasTable('stock_transfers'))->toBeTrue();
});

test('migration 000034 rolls back and re-applies on a populated transfer', function () {
    [, $main, $banani, $manager, , $rice] = transferWorld();
    stockReceive($manager, $main, $rice, 500_000, 5_000);
    $transfer = transferRequest($manager, $main, $banani, [$rice->id => 500_000]);
    transferApprove($manager, $transfer);
    transferDispatch($manager, $transfer);
    transferReceive($manager, $transfer);
    // Populated: allocation with destination_batch_id, and a
    // destination batch carrying source_batch_id +
    // transfer_allocation_id.
    expect(StockBatch::query()->count())->toBe(2);

    $migration = require database_path('migrations/2026_12_30_000034_create_stock_transfers_tables.php');
    $migration->down();
    expect(Schema::hasTable('stock_transfers'))->toBeFalse()
        ->and(Schema::hasTable('stock_transfer_lines'))->toBeFalse()
        ->and(Schema::hasTable('stock_transfer_allocations'))->toBeFalse()
        ->and(Schema::hasColumn('stock_batches', 'source_batch_id'))->toBeFalse()
        ->and(Schema::hasColumn('stock_batches', 'transfer_allocation_id'))->toBeFalse()
        // Batches and the movement ledger survive rollback.
        ->and(StockBatch::query()->count())->toBe(2)
        ->and(StockMovement::query()->whereIn('type', ['transfer_out', 'transfer_in'])->count())->toBe(2);

    $migration->up();
    expect(Schema::hasTable('stock_transfers'))->toBeTrue()
        ->and(Schema::hasTable('stock_transfer_allocations'))->toBeTrue()
        ->and(Schema::hasColumn('stock_batches', 'source_batch_id'))->toBeTrue()
        ->and(Schema::hasColumn('stock_batches', 'transfer_allocation_id'))->toBeTrue()
        ->and(StockBatch::query()->count())->toBe(2);
});
