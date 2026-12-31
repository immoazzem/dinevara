<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Actions\StockActions;
use App\Modules\Inventory\Models\CostSnapshot;
use App\Modules\Inventory\Models\Recipe;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Purchasing\Models\GoodsReceiptLine;
use App\Modules\Purchasing\Models\PurchasePriceHistory;
use App\Modules\Reports\FoodCostReportService;
use App\Modules\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function foodCostWorld(): array
{
    $tenant = Tenant::factory()->create();
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    app(TenantContext::class)->set($tenant);
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $product = Product::factory()->create([
        'tenant_id' => $tenant->id, 'category_id' => $category->id,
        'name_en' => 'Biryani', 'price_minor' => 28000, 'station' => 'kitchen',
    ]);
    $manager = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'manager']);
    $cashier = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'cashier']);

    return [$tenant, $branch, $product, $manager, $cashier];
}

function foodCostRecipe($manager, $product, array $lines)
{
    $actions = app(RecipeActions::class);
    $recipe = Recipe::query()->where('product_id', $product->id)->first()
        ?? $actions->createRecipe($manager, $product);

    return $actions->publish($manager, $actions->createDraft($manager, $recipe, $lines));
}

function foodCostServe($branch, $product, int $qty = 1)
{
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $product->id, 'qty' => $qty],
    ], (string) Str::uuid());
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->readyItem($ticketItem);
    app(KitchenActions::class)->serveItem($ticketItem->fresh());

    return $order->fresh();
}

function foodCostReceive($manager, $branch, $ingredient, int $qtyMilli, int $valuePaisa): StockBatch
{
    return app(StockActions::class)->receiveBatch($manager, $branch, $ingredient, [
        'quantity_milli' => $qtyMilli,
        'batch_value_paisa' => $valuePaisa,
        'source_type' => 'opening',
        'idempotency_key' => 'fc-receipt:'.Str::uuid(),
    ]);
}

/** Receive a purchase batch through a real PO so it classifies as purchases. */
function foodCostPurchase($manager, $branch, $supplier, $ingredient, int $qtyMilli, int $unitPriceMicro): void
{
    $actions = app(StockActions::class);
    $po = $actions->createPurchaseOrder($manager, $branch, $supplier, [
        ['ingredient_id' => $ingredient->id, 'ordered_milli' => $qtyMilli, 'unit_price_micro' => $unitPriceMicro],
    ], ['idempotency_key' => 'fc-po:'.Str::uuid()]);
    $actions->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'fc-po-order:'.Str::uuid()]);
    $actions->receivePurchaseOrder($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => $qtyMilli],
    ], ['idempotency_key' => 'fc-gr:'.Str::uuid()]);
}

test('fixture C food-cost period reconciles exactly', function () {
    [, $branch, $product, $manager] = foodCostWorld();
    $product->forceFill(['price_minor' => 30_000])->save();
    $recipes = app(RecipeActions::class);
    $stock = app(StockActions::class);
    $rice = $recipes->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $chicken = $recipes->createIngredient($manager, ['name_en' => 'Chicken', 'canonical_unit' => 'g']);
    $oil = $recipes->createIngredient($manager, ['name_en' => 'Oil', 'canonical_unit' => 'ml']);
    $spice = $recipes->createIngredient($manager, ['name_en' => 'Spice', 'canonical_unit' => 'pcs']);
    foodCostRecipe($manager, $product, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 250_000, 'wastage_bp' => 200],
        ['ingredient_id' => $chicken->id, 'quantity_milli' => 150_000],
        ['ingredient_id' => $oil->id, 'quantity_milli' => 20_000],
    ]);

    // Opening stock on the previous business date.
    Carbon::setTestNow(Carbon::parse('2026-12-30 12:00:00', 'Asia/Dhaka'));
    try {
        foodCostReceive($manager, $branch, $rice, 20_000_000, 92_000);
        foodCostReceive($manager, $branch, $chicken, 20_000_000, 440_000);
        foodCostReceive($manager, $branch, $oil, 3_000_000, 54_000);
        foodCostReceive($manager, $branch, $spice, 10_000, 10_000);
    } finally {
        Carbon::setTestNow();
    }

    Carbon::setTestNow(Carbon::parse('2026-12-31 12:00:00', 'Asia/Dhaka'));
    try {
        $supplier = $stock->createSupplier($manager, [
            'name' => 'Fixture Supplier', 'idempotency_key' => 'fc-supplier',
        ]);
        // P1 10 kg @ ৳46/kg and P2 40 kg @ ৳44.95/kg.
        foodCostPurchase($manager, $branch, $supplier, $rice, 10_000_000, 4_600_000);
        foodCostPurchase($manager, $branch, $supplier, $rice, 40_000_000, 4_495_000);

        $order = foodCostServe($branch, $product, 100);
        $billing = app(BillingActions::class);
        $invoice = $billing->issueForOrder($order, null, 150_000);
        expect($invoice->subtotal_minor)->toBe(3_000_000)
            ->and($invoice->discount_minor)->toBe(150_000)
            ->and($invoice->vat_minor)->toBe(142_500)
            ->and($invoice->total_minor)->toBe(2_992_500);
        $payment = $billing->recordPayment(
            $branch, 'bkash', $invoice->total_minor,
            [$invoice->id => $invoice->total_minor], (string) Str::uuid(), null, $invoice->total_minor,
        );
        // Refund total includes its VAT share; the food share is
        // exactly one biryani (৳300), VAT excluded from sales.
        $refund = $billing->requestRefund($payment, $invoice, 31_500, 'quality', (string) Str::uuid());
        $billing->payRefund($billing->approveRefund($refund, $manager));

        // Waste ৳120 (rice 2 kg ৳92 + spice ৳28), spoilage ৳45.
        $stock->recordMovement($manager, $branch, $rice, [
            'type' => 'waste', 'quantity_milli' => 2_000_000, 'reason' => 'prep',
            'idempotency_key' => 'fc-waste-rice',
        ]);
        $stock->recordMovement($manager, $branch, $spice, [
            'type' => 'waste', 'quantity_milli' => 2_800, 'reason' => 'prep',
            'idempotency_key' => 'fc-waste-spice',
        ]);
        $stock->recordMovement($manager, $branch, $spice, [
            'type' => 'spoilage', 'quantity_milli' => 4_500, 'reason' => 'damaged',
            'idempotency_key' => 'fc-spoilage-spice',
        ]);

        // Approved count adjustment: rice 42.5 kg expected,
        // 42 kg counted (-0.5 kg FEFO from P1 = -৳23 exactly).
        $count = $stock->openStockCount($manager, $branch, [$rice->id], [
            'idempotency_key' => 'fc-count-open',
        ]);
        $stock->submitStockCount($manager, $count, [$rice->id => 42_000_000], [
            'idempotency_key' => 'fc-count-submit',
        ]);
        $approver = TenantMembership::factory()->create([
            'tenant_id' => $manager->tenant_id, 'role' => 'manager',
        ]);
        $stock->approveStockCount($approver, $count, ['idempotency_key' => 'fc-count-approve']);

        $report = app(FoodCostReportService::class)
            ->report($manager, $branch, '2026-12-31', '2026-12-31');

        expect($report['sales']['gross_food_subtotal_paisa'])->toBe(3_000_000)
            ->and($report['sales']['discounts_paisa'])->toBe(150_000)
            ->and($report['sales']['refunded_food_share_paisa'])->toBe(30_000)
            ->and($report['sales']['net_food_sales_paisa'])->toBe(2_820_000)
            ->and($report['costs']['theoretical_cost_paisa'])->toBe(480_750)
            ->and($report['costs']['deduction_cost_paisa'])->toBe(483_300)
            ->and($report['costs']['waste_cost_paisa'])->toBe(12_000)
            ->and($report['costs']['spoilage_cost_paisa'])->toBe(4_500)
            ->and($report['costs']['actual_cost_paisa'])->toBe(499_800)
            ->and($report['costs']['variance_paisa'])->toBe(19_050)
            ->and($report['costs']['price_variance_paisa'])->toBe(2_550)
            ->and($report['costs']['usage_variance_paisa'])->toBe(16_500)
            ->and($report['percentages']['actual'])->toBe('17.72')
            ->and($report['percentages']['theoretical'])->toBe('17.05')
            ->and($report['coverage']['complete'])->toBeTrue();

        $riceRow = $report['ingredients'][$rice->id];
        expect($riceRow['opening_quantity_milli'])->toBe(20_000_000)
            ->and($riceRow['opening_value_paisa'])->toBe(92_000)
            ->and($riceRow['purchases_value_paisa'])->toBe(225_800)
            ->and($riceRow['actual_cost_paisa'])->toBe(126_500)
            ->and($riceRow['count_adjustment_value_paisa'])->toBe(-2_300)
            ->and($riceRow['closing_quantity_milli'])->toBe(42_000_000)
            ->and($riceRow['closing_value_paisa'])->toBe(189_000)
            ->and($riceRow['reference_cost_micro'])->toBe(4_500_000);

        expect($report['reconciliation']['opening_value_paisa'])->toBe(596_000)
            ->and($report['reconciliation']['purchases_value_paisa'])->toBe(225_800)
            ->and($report['reconciliation']['actual_cost_paisa'])->toBe(499_800)
            ->and($report['reconciliation']['count_adjustments_value_paisa'])->toBe(-2_300)
            ->and($report['reconciliation']['closing_value_paisa'])->toBe(319_700)
            ->and($report['reconciliation']['identity_holds'])->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

test('zero and negative net food sales present no percentage but full costs', function () {
    [, $branch, $product, $manager] = foodCostWorld();
    $recipes = app(RecipeActions::class);
    $rice = $recipes->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    foodCostRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 100_000]]);
    foodCostReceive($manager, $branch, $rice, 2_000_000, 10_000);

    Carbon::setTestNow(Carbon::parse('2026-12-31 12:00:00', 'Asia/Dhaka'));
    try {
        // Complimentary served item: cost, no sales.
        $order = foodCostServe($branch, $product, 1);
        $billing = app(BillingActions::class);
        $invoice = $billing->issueForOrder($order, null, $product->price_minor);
        $report = app(FoodCostReportService::class)
            ->report($manager, $branch, '2026-12-31', '2026-12-31');
        expect($report['sales']['net_food_sales_paisa'])->toBe(0)
            ->and($report['percentages']['actual'])->toBeNull()
            ->and($report['percentages']['status'])->toBe('n/a — no net food sales')
            ->and($report['costs']['actual_cost_paisa'])->toBe(500)
            ->and($report['sales']['complimentary_item_cost_paisa'])->toBe(500);

        // A paid refund of an earlier sale in this period makes
        // net food sales negative: still no percentage.
        $order2 = foodCostServe($branch, $product, 1);
        $invoice2 = $billing->issueForOrder($order2);
        $payment = $billing->recordPayment(
            $branch, 'bkash', $invoice2->total_minor,
            [$invoice2->id => $invoice2->total_minor], (string) Str::uuid(), null, $invoice2->total_minor,
        );
        $refund = $billing->requestRefund($payment, $invoice2, $invoice2->total_minor, 'quality', (string) Str::uuid());
        $billing->payRefund($billing->approveRefund($refund, $manager));
        // Move the invoice to the previous business date; the
        // refund stays attributed to its refund date (today).
        DB::table('invoices')->where('id', $invoice2->id)
            ->update(['business_date' => '2026-12-30']);
        $report = app(FoodCostReportService::class)
            ->report($manager, $branch, '2026-12-31', '2026-12-31');
        expect($report['sales']['net_food_sales_paisa'])->toBe(-28_000)
            ->and($report['percentages']['actual'])->toBeNull()
            ->and($report['percentages']['status'])->toBe('n/a — net refunds exceed sales')
            ->and($report['costs']['actual_cost_paisa'])->toBe(1_000);
        expect($invoice->total_minor)->toBe(0);
    } finally {
        Carbon::setTestNow();
    }
});

test('no recipe, missing reference and unknown cost flag incomplete instead of zero', function () {
    [, $branch, $product, $manager] = foodCostWorld();
    Carbon::setTestNow(Carbon::parse('2026-12-31 12:00:00', 'Asia/Dhaka'));
    try {
        // No recipe at all.
        $order = foodCostServe($branch, $product, 1);
        app(BillingActions::class)->issueForOrder($order);
        $report = app(FoodCostReportService::class)
            ->report($manager, $branch, '2026-12-31', '2026-12-31');
        expect($report['coverage']['complete'])->toBeFalse()
            ->and($report['coverage']['no_recipe_item_count'])->toBe(1)
            ->and($report['sales']['no_recipe_revenue_paisa'])->toBe(28_000)
            ->and($report['costs']['theoretical_cost_paisa'])->toBeNull()
            ->and($report['percentages']['actual'])->toBeNull();

        // Recipe ingredient with a shortage and no cost basis:
        // theoretical incomplete, shortage estimated separately.
        $recipes = app(RecipeActions::class);
        $saffron = $recipes->createIngredient($manager, ['name_en' => 'Saffron', 'canonical_unit' => 'g']);
        foodCostRecipe($manager, $product, [['ingredient_id' => $saffron->id, 'quantity_milli' => 10_000]]);
        foodCostServe($branch, $product, 1);
        $report = app(FoodCostReportService::class)
            ->report($manager, $branch, '2026-12-31', '2026-12-31');
        expect($report['coverage']['missing_reference_ingredient_ids'])->toContain($saffron->id)
            ->and($report['costs']['theoretical_cost_paisa'])->toBeNull()
            ->and($report['shortages']['unresolved_quantity_milli'])->toBe(10_000)
            ->and($report['shortages']['estimate_paisa'])->toBeNull()
            ->and($report['reconciliation']['identity_holds'])->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

test('transfers, in-transit, supplier return and shortage stay classified separately', function () {
    [$tenant, $branch, $product, $manager] = foodCostWorld();
    $other = $tenant->branches()->create(['name' => 'Banani', 'slug' => 'banani', 'is_active' => true]);
    $recipes = app(RecipeActions::class);
    $stock = app(StockActions::class);
    $rice = $recipes->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    foodCostRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 600_000]]);

    Carbon::setTestNow(Carbon::parse('2026-12-31 12:00:00', 'Asia/Dhaka'));
    try {
        $supplier = $stock->createSupplier($manager, [
            'name' => 'Return Supplier', 'idempotency_key' => 'fc-return-supplier',
        ]);
        foodCostPurchase($manager, $branch, $supplier, $rice, 1_000_000, 5_000_000);
        // Serve 600 g (shortage-free), then return 800 g: 400 g
        // physical + 400 g consumed variance, credit ৳40.
        foodCostServe($branch, $product, 1);
        $receiptLine = DB::table('goods_receipt_lines')->first();
        $stock->recordSupplierReturn(
            $manager,
            GoodsReceiptLine::withoutTenantScope()->findOrFail($receiptLine->id),
            ['quantity_milli' => 800_000, 'reason' => 'quality', 'idempotency_key' => 'fc-return'],
        );
        // Transfer remaining stock in: opening at other branch is
        // separate; send 100 g from a fresh manual batch and
        // leave it approved (in transit at period end).
        foodCostReceive($manager, $branch, $rice, 1_000_000, 5_000);
        $transfer = $stock->requestStockTransfer($manager, $branch, $other, [
            $rice->id => 100_000,
        ], ['idempotency_key' => 'fc-transfer-request']);
        $stock->approveStockTransfer($manager, $transfer, ['idempotency_key' => 'fc-transfer-approve']);

        $report = app(FoodCostReportService::class)
            ->report($manager, $branch, '2026-12-31', '2026-12-31');
        $row = $report['ingredients'][$rice->id];
        expect($row['purchases_value_paisa'])->toBe(5_000)
            ->and($row['other_receipts_value_paisa'])->toBe(5_000)
            ->and($row['supplier_returns_value_paisa'])->toBe(4_000)
            ->and($row['deduction_cost_paisa'])->toBe(3_000)
            // Consumed-return variance reduces actual cost.
            ->and($row['valuation_adjustment_expense_paisa'])->toBe(-2_000)
            ->and($row['actual_cost_paisa'])->toBe(1_000)
            ->and($row['transfers_out_value_paisa'])->toBe(500)
            ->and($row['closing_quantity_milli'])->toBe(900_000)
            ->and($row['closing_value_paisa'])->toBe(4_500)
            ->and($report['reconciliation']['in_transit_quantity_milli'])->toBe(100_000)
            ->and($report['reconciliation']['in_transit_value_paisa'])->toBe(500)
            ->and($report['reconciliation']['identity_holds'])->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

test('period close snapshots reference costs immutably and reproducibly', function () {
    [, $branch, $product, $manager] = foodCostWorld();
    $recipes = app(RecipeActions::class);
    $rice = $recipes->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    foodCostRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 100_000]]);

    Carbon::setTestNow(Carbon::parse('2026-12-31 12:00:00', 'Asia/Dhaka'));
    try {
        foodCostReceive($manager, $branch, $rice, 100_000, 500);
        foodCostServe($branch, $product, 1);
        // Closing stock is zero: reference falls back to price
        // history as of period end.
        $supplier = app(StockActions::class)->createSupplier($manager, [
            'name' => 'History Supplier', 'idempotency_key' => 'fc-history-supplier',
        ]);
        PurchasePriceHistory::create([
            'tenant_id' => $manager->tenant_id, 'ingredient_id' => $rice->id,
            'supplier_id' => $supplier->id, 'unit_cost_micro' => 5_000_000,
            'effective_at' => Carbon::parse('2026-12-31 10:00:00', 'Asia/Dhaka')->utc(),
        ]);

        $service = app(FoodCostReportService::class);
        $snapshots = $service->closePeriod($manager, $branch, '2026-12-31', '2026-12-31');
        expect($snapshots)->toHaveCount(1)
            ->and($snapshots->sole()->reference_cost_micro)->toBe(5_000_000);
        // Idempotent close returns the same snapshot.
        expect($service->closePeriod($manager, $branch, '2026-12-31', '2026-12-31')->sole()->id)
            ->toBe($snapshots->sole()->id)
            ->and(CostSnapshot::query()->count())->toBe(1);
        expect(fn () => $snapshots->sole()->update(['reference_cost_micro' => 1]))
            ->toThrow(RuntimeException::class);
        // Bulk write bypassing Eloquent: the database trigger
        // refuses too (savepoint so PG can continue after).
        expect(fn () => DB::transaction(fn () => DB::table('cost_snapshots')
            ->where('id', $snapshots->sole()->id)
            ->update(['reference_cost_micro' => 1])))->toThrow(Throwable::class);

        // A later correction to price history does not change
        // the closed period's reference cost.
        PurchasePriceHistory::create([
            'tenant_id' => $manager->tenant_id, 'ingredient_id' => $rice->id,
            'supplier_id' => $supplier->id, 'unit_cost_micro' => 9_000_000,
            'effective_at' => Carbon::parse('2026-12-31 11:00:00', 'Asia/Dhaka')->utc(),
        ]);
        $report = $service->report($manager, $branch, '2026-12-31', '2026-12-31');
        expect($report['snapshot']['used'])->toBeTrue()
            ->and($report['ingredients'][$rice->id]['reference_cost_micro'])->toBe(5_000_000)
            ->and($report['costs']['theoretical_cost_paisa'])->toBe(500);

        // Populated rollback refuses; snapshots are evidence.
        $migration = require database_path('migrations/2026_12_31_000037_create_cost_snapshots_table.php');
        expect(fn () => $migration->down())->toThrow(RuntimeException::class);
        expect(Schema::hasTable('cost_snapshots'))->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

test('food-cost report is role and branch gated', function () {
    [$tenant, $branch, , $manager, $cashier] = foodCostWorld();
    $accountant = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'accountant',
    ]);
    $otherBranch = $tenant->branches()->create(['name' => 'Banani', 'slug' => 'banani', 'is_active' => true]);
    $pinned = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'manager', 'branch_id' => $otherBranch->id,
    ]);
    $service = app(FoodCostReportService::class);

    expect(RolePermissions::allows($manager, 'reports.foodcost.view'))->toBeTrue()
        ->and(RolePermissions::allows($accountant, 'reports.foodcost.view'))->toBeTrue()
        ->and(RolePermissions::allows($cashier, 'reports.foodcost.view'))->toBeFalse();
    expect(fn () => $service->report($cashier, $branch, '2026-12-31', '2026-12-31'))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $service->report($pinned, $branch, '2026-12-31', '2026-12-31'))
        ->toThrow(AuthorizationException::class);
    // Accountant reads but cannot close a period (a write).
    expect($service->report($accountant, $branch, '2026-12-31', '2026-12-31')['branch_id'])
        ->toBe($branch->id);
    expect(fn () => $service->closePeriod($accountant, $branch, '2026-12-31', '2026-12-31'))
        ->toThrow(AuthorizationException::class);
    expect(StockBatch::query()->count())->toBe(0);
});

test('unknown-cost consumption and expiry spoilage are flagged and itemised once', function () {
    [, $branch, $product, $manager] = foodCostWorld();
    $recipes = app(RecipeActions::class);
    $rice = $recipes->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    foodCostRecipe($manager, $product, [['ingredient_id' => $rice->id, 'quantity_milli' => 100_000]]);

    Carbon::setTestNow(Carbon::parse('2026-12-31 12:00:00', 'Asia/Dhaka'));
    try {
        // Unknown-cost batch (count variance with no cost
        // basis): consuming it must not become known zero.
        StockBatch::create([
            'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id,
            'ingredient_id' => $rice->id, 'received_at' => now(),
            'quantity_milli' => 100_000, 'remaining_milli' => 100_000,
            'unit_cost_micro' => 0, 'batch_value_paisa' => 0,
            'source_type' => 'count_variance_unknown_cost', 'status' => 'active',
        ]);
        // Expired batch written off: spoilage sub-line, once.
        $expired = StockBatch::create([
            'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id,
            'ingredient_id' => $rice->id, 'received_at' => now()->subDays(5),
            'expiry_date' => '2026-12-30',
            'quantity_milli' => 200_000, 'remaining_milli' => 200_000,
            'unit_cost_micro' => 5_000_000, 'batch_value_paisa' => 1_000,
            'source_type' => 'opening', 'status' => 'expired',
        ]);
        DB::table('stock_movements')->insert([
            'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id,
            'ingredient_id' => $rice->id, 'batch_id' => $expired->id,
            'type' => 'receipt', 'quantity_milli' => 200_000, 'cost_paisa' => 1_000,
            'business_date' => '2026-12-31', 'created_at' => now(),
        ]);
        app(StockActions::class)->writeOffExpiredBatch($manager, $expired, [
            'reason' => 'expiry', 'idempotency_key' => 'fc-expiry-writeoff',
        ]);
        $order = foodCostServe($branch, $product, 1);
        app(BillingActions::class)->issueForOrder($order);

        $report = app(FoodCostReportService::class)
            ->report($manager, $branch, '2026-12-31', '2026-12-31');
        expect($report['costs']['spoilage_cost_paisa'])->toBe(1_000)
            ->and($report['costs']['expiry_spoilage_cost_paisa'])->toBe(1_000)
            ->and($report['costs']['actual_cost_paisa'])->toBeNull()
            ->and($report['costs']['known_actual_cost_paisa'])->toBe(1_000)
            ->and($report['percentages']['actual'])->toBeNull()
            ->and($report['coverage']['incomplete_reasons'])->toContain('unknown_cost_movements')
            ->and($report['reconciliation']['identity_holds'])->toBeNull()
            ->and($report['reconciliation']['closing_value_paisa'])->toBeNull();
    } finally {
        Carbon::setTestNow();
    }
});
