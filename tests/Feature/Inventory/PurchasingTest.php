<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Actions\StockActions;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Purchasing\Models\GoodsReceipt;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\PurchasePriceHistory;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierCreditLedgerEntry;
use App\Modules\Tenancy\Models\TenantSetting;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function purchasingWorld(): array
{
    [$tenant, $branch, , $manager, $cashier] = stockWorld();
    $rice = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $supplier = app(StockActions::class)->createSupplier($manager, [
        'name' => 'Karim Traders', 'contact' => '01700000000',
        'idempotency_key' => 'supplier:'.Str::uuid(),
    ]);

    return [$tenant, $branch, $manager, $cashier, $rice, $supplier];
}

/** PO line: 10 kg rice @ ৳46/kg = 4,600,000 micro-paisa/g, ৳460.00. */
function purchasingOrder($manager, $branch, $supplier, $rice, array $extra = []): PurchaseOrder
{
    return app(StockActions::class)->createPurchaseOrder($manager, $branch, $supplier, [
        ['ingredient_id' => $rice->id, 'ordered_milli' => 10_000_000, 'unit_price_micro' => 4_600_000],
    ], array_merge(['idempotency_key' => 'po:'.Str::uuid()], $extra));
}

function purchasingReceive($manager, $po, array $lines, array $extra = []): GoodsReceipt
{
    return app(StockActions::class)->receivePurchaseOrder($manager, $po, $lines, array_merge([
        'idempotency_key' => 'gr:'.Str::uuid(),
    ], $extra));
}

test('supplier and PO lifecycle: draft moves nothing, order, partial then full receipt at snapshot value', function () {
    [, $branch, $manager, $cashier, $rice, $supplier] = purchasingWorld();

    // Replay + conflict on supplier creation.
    $again = app(StockActions::class)->createSupplier($manager, [
        'name' => 'Karim Traders', 'contact' => '01700000000',
        'idempotency_key' => $supplier->idempotency_key,
    ]);
    expect($again->id)->toBe($supplier->id)->and(Supplier::query()->count())->toBe(1);
    expect(fn () => app(StockActions::class)->createSupplier($manager, [
        'name' => 'Other', 'idempotency_key' => $supplier->idempotency_key,
    ]))->toThrow(ValidationException::class);
    // Cashier cannot manage purchasing.
    expect(fn () => purchasingOrder($cashier, $branch, $supplier, $rice))
        ->toThrow(AuthorizationException::class);

    $po = purchasingOrder($manager, $branch, $supplier, $rice, [
        'idempotency_key' => 'po-1', 'supplier_invoice_no' => 'INV-100',
    ]);
    expect($po->status)->toBe('draft')
        ->and($po->lines->sole()->line_value_paisa)->toBe(46_000)
        ->and(StockBatch::query()->count())->toBe(0);
    expect(purchasingOrder($manager, $branch, $supplier, $rice, [
        'idempotency_key' => 'po-1', 'supplier_invoice_no' => 'INV-100',
    ])->id)->toBe($po->id);
    // Same supplier invoice on another PO is a duplicate.
    expect(fn () => purchasingOrder($manager, $branch, $supplier, $rice, ['supplier_invoice_no' => 'INV-100']))
        ->toThrow(ValidationException::class);
    // Draft cannot receive.
    expect(fn () => purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 1_000_000],
    ]))->toThrow(ValidationException::class);

    $ordered = app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-1-order']);
    expect($ordered->status)->toBe('ordered')
        ->and(app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-1-order'])->status)->toBe('ordered');

    $lineId = $po->lines->sole()->id;
    $first = purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $lineId, 'accepted_milli' => 4_000_000, 'expiry_date' => '2027-03-01'],
    ], ['idempotency_key' => 'gr-1', 'supplier_invoice_no' => 'INV-100']);
    $batch = StockBatch::query()->sole();
    expect($first->lines->sole()->accepted_value_paisa)->toBe(18_400)
        ->and($batch->quantity_milli)->toBe(4_000_000)
        ->and($batch->batch_value_paisa)->toBe(18_400)
        ->and($batch->unit_cost_micro)->toBe(4_600_000)
        ->and($batch->source_type)->toBe('purchase')
        ->and($po->fresh()->status)->toBe('partially_received')
        ->and($po->fresh()->lines->sole()->received_milli)->toBe(4_000_000);
    $movement = StockMovement::query()->where('type', 'receipt')->sole();
    expect($movement->quantity_milli)->toBe(4_000_000)->and($movement->cost_paisa)->toBe(18_400)
        ->and($movement->reference_type)->toBe('goods_receipt');
    // Price history appended from the snapshot.
    $history = PurchasePriceHistory::query()->sole();
    expect($history->unit_cost_micro)->toBe(4_600_000)
        ->and($history->supplier_id)->toBe($supplier->id)
        ->and($history->goods_receipt_id)->toBe($first->id);
    // Exact replay creates nothing twice.
    expect(purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $lineId, 'accepted_milli' => 4_000_000, 'expiry_date' => '2027-03-01'],
    ], ['idempotency_key' => 'gr-1', 'supplier_invoice_no' => 'INV-100'])->id)->toBe($first->id)
        ->and(StockBatch::query()->count())->toBe(1);

    // Over-receipt at 0% tolerance rejects whole, unchanged.
    expect(fn () => purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $lineId, 'accepted_milli' => 6_000_001],
    ]))->toThrow(ValidationException::class);
    expect(StockBatch::query()->count())->toBe(1)
        ->and($po->fresh()->lines->sole()->received_milli)->toBe(4_000_000);

    purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $lineId, 'accepted_milli' => 6_000_000],
    ]);
    expect($po->fresh()->status)->toBe('received')
        ->and((int) StockBatch::query()->sum('batch_value_paisa'))->toBe(46_000)
        ->and(PurchasePriceHistory::query()->count())->toBe(2);
    // Fully received PO cannot receive or cancel.
    expect(fn () => purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $lineId, 'accepted_milli' => 1],
    ]))->toThrow(ValidationException::class);
    expect(fn () => app(StockActions::class)->cancelPurchaseOrder($manager, $po, ['idempotency_key' => 'po-1-cancel']))
        ->toThrow(ValidationException::class);
});

test('damaged goods never enter stock and grant supplier credit from the price snapshot; replacement completes', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-d-order']);
    $lineId = $po->lines->sole()->id;

    // 8 kg accepted, 2 kg damaged of the 10 kg ordered.
    $receipt = purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $lineId, 'accepted_milli' => 8_000_000, 'damaged_milli' => 2_000_000],
    ], ['idempotency_key' => 'gr-damaged']);
    $line = $receipt->lines->sole();
    expect($line->received_milli)->toBe(10_000_000)
        ->and($line->accepted_value_paisa)->toBe(36_800)
        ->and($line->damaged_credit_paisa)->toBe(9_200)
        ->and((int) StockBatch::query()->sum('quantity_milli'))->toBe(8_000_000)
        ->and($po->fresh()->status)->toBe('partially_received')
        ->and($po->fresh()->lines->sole()->damaged_milli)->toBe(2_000_000);
    $credit = SupplierCreditLedgerEntry::query()->sole();
    expect($credit->entry_type)->toBe('credit_grant')
        ->and($credit->amount_paisa)->toBe(9_200)
        ->and(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(9_200);
    // Replay grants no second credit.
    purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $lineId, 'accepted_milli' => 8_000_000, 'damaged_milli' => 2_000_000],
    ], ['idempotency_key' => 'gr-damaged']);
    expect(SupplierCreditLedgerEntry::query()->count())->toBe(1);

    // Replacement delivery fills the accepted quantity.
    purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $lineId, 'accepted_milli' => 2_000_000],
    ]);
    expect($po->fresh()->status)->toBe('received')
        ->and((int) StockBatch::query()->sum('quantity_milli'))->toBe(10_000_000)
        ->and((int) StockBatch::query()->sum('batch_value_paisa'))->toBe(46_000);
});

test('cumulative proportional rounding across partial receipts reconciles to the line value exactly', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    // 3 pcs-equivalent milli units for 2 paisa total: thirds.
    $po = app(StockActions::class)->createPurchaseOrder($manager, $branch, $supplier, [
        ['ingredient_id' => $rice->id, 'ordered_milli' => 3_000, 'unit_price_micro' => 666_667],
    ], ['idempotency_key' => 'po-round']);
    expect($po->lines->sole()->line_value_paisa)->toBe(2);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-round-order']);
    $lineId = $po->lines->sole()->id;
    foreach ([1_000, 1_000, 1_000] as $qty) {
        purchasingReceive($manager, $po, [['purchase_order_line_id' => $lineId, 'accepted_milli' => $qty]]);
    }
    expect(StockBatch::query()->orderBy('id')->pluck('batch_value_paisa')->all())->toBe([1, 0, 1])
        ->and($po->fresh()->status)->toBe('received');
});

test('cancel draft/ordered with no receipts; inactive supplier cannot take new orders; cross-tenant rejected', function () {
    [$tenant, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    $cancelled = app(StockActions::class)->cancelPurchaseOrder($manager, $po, [
        'idempotency_key' => 'po-cancel', 'reason' => 'changed mind',
    ]);
    expect($cancelled->status)->toBe('cancelled')
        ->and(app(StockActions::class)->cancelPurchaseOrder($manager, $po, [
            'idempotency_key' => 'po-cancel', 'reason' => 'changed mind',
        ])->status)->toBe('cancelled');
    expect(fn () => app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-cancel-order']))
        ->toThrow(ValidationException::class);

    app(StockActions::class)->setSupplierActive($manager, $supplier, false);
    expect($supplier->fresh()->is_active)->toBeFalse();
    expect(fn () => purchasingOrder($manager, $branch, $supplier, $rice))->toThrow(ValidationException::class);

    // Another tenant's ingredient / supplier cannot join this PO.
    $otherManager = TenantMembership::factory()->create(['role' => 'manager']);
    $otherRice = app(RecipeActions::class)->createIngredient($otherManager, ['name_en' => 'Other', 'canonical_unit' => 'g']);
    app(StockActions::class)->setSupplierActive($manager, $supplier, true);
    expect(fn () => app(StockActions::class)->createPurchaseOrder($manager, $branch, $supplier, [
        ['ingredient_id' => $otherRice->id, 'ordered_milli' => 1_000, 'unit_price_micro' => 1_000_000],
    ], ['idempotency_key' => 'po-cross']))->toThrow(ValidationException::class);
    expect(PurchaseOrder::query()->where('tenant_id', $tenant->id)->count())->toBe(1);
});

test('over-receipt tolerance is a tenant setting, default 0%', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    TenantSetting::create([
        'tenant_id' => $branch->tenant_id, 'branch_id' => null,
        'key' => 'purchasing.over_receipt_tolerance_bp', 'value' => ['v' => 500], // 5%
    ]);
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-tol-order']);
    $lineId = $po->lines->sole()->id;
    purchasingReceive($manager, $po, [['purchase_order_line_id' => $lineId, 'accepted_milli' => 10_500_000]]);
    expect($po->fresh()->status)->toBe('received')
        ->and((int) StockBatch::query()->sum('batch_value_paisa'))->toBe(48_300);
});

test('price history is append-only with as-of reads; migration rollback is populated-safe', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-hist-order']);
    purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 10_000_000],
    ], ['received_at' => '2026-12-30T10:00:00Z']);
    expect(app(StockActions::class)->purchaseUnitPriceMicroAsOf($rice, '2026-12-30T09:00:00Z'))->toBeNull()
        ->and(app(StockActions::class)->purchaseUnitPriceMicroAsOf($rice, '2026-12-30T11:00:00Z'))->toBe(4_600_000);
    expect(fn () => PurchasePriceHistory::query()->sole()->update(['unit_cost_micro' => 1]))
        ->toThrow(RuntimeException::class);
    expect(fn () => PurchasePriceHistory::query()->sole()->delete())->toThrow(RuntimeException::class);

    // Populated rollback refuses: dropping the purchasing
    // tables would destroy the receipt/credit/price-history
    // evidence (and the invoice + idempotency duplicate
    // guards) while the received batch and its movement
    // survive pointing at receipt ids a re-apply would reuse
    // for unrelated rows. Schema and data stay untouched.
    $migration = require database_path('migrations/2026_12_30_000035_create_purchasing_tables.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(Schema::hasTable('suppliers'))->toBeTrue()
        ->and(Schema::hasTable('goods_receipts'))->toBeTrue()
        ->and(StockBatch::query()->count())->toBe(1)
        ->and(PurchaseOrder::query()->sole()->status)->toBe('received')
        ->and(PurchasePriceHistory::query()->count())->toBe(1);
});

test('migration rollback succeeds with only draft/cancelled paperwork and re-applies', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $draft = purchasingOrder($manager, $branch, $supplier, $rice);
    $cancelled = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->cancelPurchaseOrder($manager, $cancelled, ['idempotency_key' => 'po-rb-cancel']);
    expect($draft->status)->toBe('draft');

    $migration = require database_path('migrations/2026_12_30_000035_create_purchasing_tables.php');
    $migration->down();
    expect(Schema::hasTable('suppliers'))->toBeFalse()
        ->and(Schema::hasTable('purchase_orders'))->toBeFalse();
    $migration->up();
    expect(Schema::hasTable('suppliers'))->toBeTrue()
        ->and(Schema::hasTable('purchase_orders'))->toBeTrue();
});

test('migration rollback refuses an ordered purchase order with no receipt yet', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice, ['supplier_invoice_no' => 'INV-ORDERED']);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-rb-order']);

    $migration = require database_path('migrations/2026_12_30_000035_create_purchasing_tables.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(PurchaseOrder::query()->sole()->supplier_invoice_no)->toBe('INV-ORDERED');
    // Cancelling after ordering does not erase the evidence:
    // the supplier saw this order and invoice.
    app(StockActions::class)->cancelPurchaseOrder($manager, $po, ['idempotency_key' => 'po-rb-order-cancel']);
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(PurchaseOrder::query()->sole()->status)->toBe('cancelled');
});

test('supplier invoice is filled in once by the first receipt, then write-once', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-inv-order']);
    purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 1_000_000],
    ], ['supplier_invoice_no' => 'INV-FIRST']);
    expect($po->fresh()->supplier_invoice_no)->toBe('INV-FIRST');
    expect(fn () => purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 1_000_000],
    ], ['supplier_invoice_no' => 'INV-SECOND']))->toThrow(ValidationException::class);
});

test('PO snapshots and purchasing evidence are immutable at model and database level', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice, ['supplier_invoice_no' => 'INV-IMM']);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-imm-order']);
    $lineId = $po->lines->sole()->id;
    // Partial receipt with damage: batch + credit + history.
    $receipt = purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $lineId, 'accepted_milli' => 8_000_000, 'damaged_milli' => 2_000_000],
    ]);
    $line = PurchaseOrderLine::query()->sole();
    $receiptLine = $receipt->lines->sole();
    $credit = SupplierCreditLedgerEntry::query()->sole();

    // Snapshot tampering through Eloquent is refused.
    expect(fn () => $line->update(['unit_price_micro' => 1]))->toThrow(RuntimeException::class)
        ->and(fn () => $line->update(['line_value_paisa' => 1]))->toThrow(RuntimeException::class)
        ->and(fn () => $line->update(['ordered_milli' => 1]))->toThrow(RuntimeException::class)
        ->and(fn () => $line->delete())->toThrow(RuntimeException::class)
        ->and(fn () => $po->fresh()->update(['supplier_invoice_no' => 'INV-OTHER']))->toThrow(RuntimeException::class)
        ->and(fn () => $receipt->update(['supplier_invoice_no' => 'INV-OTHER']))->toThrow(RuntimeException::class)
        ->and(fn () => $receiptLine->update(['accepted_value_paisa' => 1]))->toThrow(RuntimeException::class)
        ->and(fn () => $receiptLine->delete())->toThrow(RuntimeException::class)
        ->and(fn () => $credit->update(['amount_paisa' => 1]))->toThrow(RuntimeException::class)
        ->and(fn () => $credit->delete())->toThrow(RuntimeException::class)
        ->and(fn () => $supplier->update(['idempotency_key' => 'supplier:other']))->toThrow(RuntimeException::class);
    // Bulk writes bypassing Eloquent are refused by triggers.
    // Savepoints: a trigger rejection aborts the PostgreSQL
    // transaction unless nested.
    $bulk = fn (callable $work) => expect(fn () => DB::transaction($work))->toThrow(Exception::class);
    $bulk(fn () => DB::table('purchase_order_lines')->where('id', $lineId)->update(['unit_price_micro' => 1]));
    $bulk(fn () => DB::table('purchase_order_lines')->where('id', $lineId)->update(['line_value_paisa' => 1]));
    $bulk(fn () => DB::table('purchase_order_lines')->where('id', $lineId)->delete());
    $bulk(fn () => DB::table('purchase_order_lines')->insert([
        'tenant_id' => $line->tenant_id, 'purchase_order_id' => $po->id,
        'ingredient_id' => $rice->id, 'ordered_milli' => 1_000,
        'unit_price_micro' => 1, 'line_value_paisa' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]));
    $bulk(fn () => DB::table('purchase_orders')->where('id', $po->id)->update(['supplier_invoice_no' => 'INV-OTHER']));
    $bulk(fn () => DB::table('goods_receipt_lines')->where('id', $receiptLine->id)->update(['damaged_credit_paisa' => 0]));
    $bulk(fn () => DB::table('supplier_credit_ledger')->where('id', $credit->id)->delete());
    $bulk(fn () => DB::table('purchase_price_history')->update(['unit_cost_micro' => 1]));
    $bulk(fn () => DB::table('purchase_price_history')->delete());

    // Nothing moved; the replacement receipt still values
    // from the original snapshot and completes the PO.
    expect($line->fresh()->unit_price_micro)->toBe(4_600_000)
        ->and($line->fresh()->line_value_paisa)->toBe(46_000)
        ->and(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(9_200);
    purchasingReceive($manager, $po, [['purchase_order_line_id' => $lineId, 'accepted_milli' => 2_000_000]]);
    expect($po->fresh()->status)->toBe('received')
        ->and((int) StockBatch::query()->sum('batch_value_paisa'))->toBe(46_000);
    // Supplier name/active stay editable.
    app(StockActions::class)->setSupplierActive($manager, $supplier, false);
    expect($supplier->fresh()->is_active)->toBeFalse();
});

test('draft creation replay returns the original after supplier and ingredient deactivation', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice, ['idempotency_key' => 'po-replay-draft']);

    $rice->update(['is_active' => false]);
    app(StockActions::class)->setSupplierActive($manager, $supplier, false);

    // Exact replay is not a new order: active-state checks
    // must not reject returning the original draft.
    expect(purchasingOrder($manager, $branch, $supplier, $rice, ['idempotency_key' => 'po-replay-draft'])->id)
        ->toBe($po->id)
        ->and(PurchaseOrder::query()->count())->toBe(1);
    // A genuinely new draft still requires active supplier
    // and ingredient.
    expect(fn () => purchasingOrder($manager, $branch, $supplier, $rice))->toThrow(ValidationException::class);
    app(StockActions::class)->setSupplierActive($manager, $supplier, true);
    expect(fn () => purchasingOrder($manager, $branch, $supplier, $rice))->toThrow(ValidationException::class);
    // Ordering the existing draft re-checks ingredient
    // activity, like it re-checks the supplier.
    expect(fn () => app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-replay-order']))
        ->toThrow(ValidationException::class);
    $rice->update(['is_active' => true]);
    expect(app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-replay-order'])->status)
        ->toBe('ordered');
});

test('actor attribution is historical: deleting the membership keeps PO and receipt actor ids', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-actor-order']);
    $receipt = purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 1_000_000],
    ]);
    $cancelled = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->cancelPurchaseOrder($manager, $cancelled, ['idempotency_key' => 'po-actor-cancel']);
    $managerId = $manager->id;
    expect($po->fresh()->created_by_membership_id)->toBe($managerId)
        ->and($po->fresh()->ordered_by_membership_id)->toBe($managerId)
        ->and($receipt->received_by_membership_id)->toBe($managerId)
        ->and($cancelled->fresh()->cancelled_by_membership_id)->toBe($managerId);

    // The actor columns sit on immutable/append-only evidence:
    // an ON DELETE SET NULL foreign key would UPDATE that
    // evidence and trip its guard trigger, making the staff
    // membership undeletable. Like stock_movements, the ids
    // are historical attribution with no FK, so the membership
    // deletes cleanly and the recorded ids stay as recorded.
    DB::table('tenant_memberships')->where('id', $managerId)->delete();

    expect(DB::table('tenant_memberships')->where('id', $managerId)->exists())->toBeFalse()
        ->and($po->fresh()->created_by_membership_id)->toBe($managerId)
        ->and($po->fresh()->ordered_by_membership_id)->toBe($managerId)
        ->and($receipt->fresh()->received_by_membership_id)->toBe($managerId)
        ->and($cancelled->fresh()->cancelled_by_membership_id)->toBe($managerId);
});

test('lines of a cancelled-after-ordering PO cannot be deleted; never-ordered cancelled lines can', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $ordered = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $ordered, ['idempotency_key' => 'po-line-del-order']);
    app(StockActions::class)->cancelPurchaseOrder($manager, $ordered, ['idempotency_key' => 'po-line-del-cancel']);
    $orderedLineId = $ordered->lines->sole()->id;

    // Cancelling after ordering does not erase the snapshot
    // evidence the supplier saw (same rule as PO deletion).
    expect(fn () => DB::transaction(
        fn () => DB::table('purchase_order_lines')->where('id', $orderedLineId)->delete()
    ))->toThrow(Exception::class);
    expect(PurchaseOrderLine::query()->whereKey($orderedLineId)->exists())->toBeTrue()
        ->and(fn () => PurchaseOrderLine::query()->findOrFail($orderedLineId)->delete())
        ->toThrow(RuntimeException::class);

    $neverOrdered = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->cancelPurchaseOrder($manager, $neverOrdered, ['idempotency_key' => 'po-line-del-never']);
    DB::table('purchase_order_lines')->where('id', $neverOrdered->lines->sole()->id)->delete();
    expect(PurchaseOrderLine::query()->where('purchase_order_id', $neverOrdered->id)->exists())->toBeFalse();
});
