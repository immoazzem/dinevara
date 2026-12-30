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

    // Rollback order: 000036 (returns) first, then 000035.
    $returns = require database_path('migrations/2026_12_31_000036_supplier_returns_and_credit_application.php');
    $returns->down();
    $migration = require database_path('migrations/2026_12_30_000035_create_purchasing_tables.php');
    $migration->down();
    expect(Schema::hasTable('suppliers'))->toBeFalse()
        ->and(Schema::hasTable('purchase_orders'))->toBeFalse();
    $migration->up();
    $returns->up();
    expect(Schema::hasTable('suppliers'))->toBeTrue()
        ->and(Schema::hasTable('purchase_orders'))->toBeTrue()
        ->and(Schema::hasTable('supplier_returns'))->toBeTrue();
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

test('supplier return of on-hand stock posts a return movement and credit at batch cumulative value', function () {
    [, $branch, $manager, $cashier, $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-ret-order']);
    $receipt = purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 10_000_000],
    ]);
    $receiptLine = $receipt->lines->sole();

    expect(fn () => app(StockActions::class)->recordSupplierReturn($cashier, $receiptLine, [
        'quantity_milli' => 1_000_000, 'reason' => 'wrong grade', 'idempotency_key' => 'ret-cashier',
    ]))->toThrow(AuthorizationException::class);

    $return = app(StockActions::class)->recordSupplierReturn($manager, $receiptLine, [
        'quantity_milli' => 4_000_000, 'reason' => 'wrong grade',
        'debit_reference' => 'DN-1', 'idempotency_key' => 'ret-1',
    ]);
    expect($return->status)->toBe('credited')
        ->and($return->physical_milli)->toBe(4_000_000)
        ->and($return->consumed_milli)->toBe(0)
        ->and($return->credit_amount_paisa)->toBe(18_400)
        ->and($return->debit_reference)->toBe('DN-1')
        ->and(StockBatch::query()->sole()->remaining_milli)->toBe(6_000_000)
        ->and(StockBatch::query()->sole()->allocated_milli)->toBe(4_000_000)
        ->and(StockBatch::query()->sole()->allocated_value_paisa)->toBe(18_400)
        ->and($po->fresh()->lines->sole()->returned_milli)->toBe(4_000_000)
        ->and(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(18_400);
    $movement = StockMovement::query()->where('type', 'return')->sole();
    expect($movement->quantity_milli)->toBe(-4_000_000)
        ->and($movement->cost_paisa)->toBe(-18_400)
        ->and($movement->reference_type)->toBe('supplier_return')
        ->and($movement->reference_id)->toBe($return->id);
    $credit = SupplierCreditLedgerEntry::query()->sole();
    expect($credit->entry_type)->toBe('credit_grant')
        ->and($credit->source_type)->toBe('supplier_return')
        ->and($credit->source_id)->toBe($return->id);

    // Exact replay posts nothing twice; a different payload
    // under the same key conflicts; over-return rejects whole.
    expect(app(StockActions::class)->recordSupplierReturn($manager, $receiptLine, [
        'quantity_milli' => 4_000_000, 'reason' => 'wrong grade',
        'debit_reference' => 'DN-1', 'idempotency_key' => 'ret-1',
    ])->id)->toBe($return->id)
        ->and(StockMovement::query()->where('type', 'return')->count())->toBe(1)
        ->and(SupplierCreditLedgerEntry::query()->count())->toBe(1);
    expect(fn () => app(StockActions::class)->recordSupplierReturn($manager, $receiptLine, [
        'quantity_milli' => 1_000_000, 'reason' => 'wrong grade', 'idempotency_key' => 'ret-1',
    ]))->toThrow(ValidationException::class);
    expect(fn () => app(StockActions::class)->recordSupplierReturn($manager, $receiptLine, [
        'quantity_milli' => 6_000_001, 'reason' => 'too much', 'idempotency_key' => 'ret-over',
    ]))->toThrow(ValidationException::class);
    expect(StockBatch::query()->sole()->remaining_milli)->toBe(6_000_000)
        ->and($po->fresh()->lines->sole()->returned_milli)->toBe(4_000_000);
});

test('supplier return split: on-hand part moves physically, consumed part is a cost variance', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-ret2-order']);
    $receipt = purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 10_000_000],
    ]);
    // 6 kg wasted/consumed, 4 kg on hand; return 6 kg.
    app(StockActions::class)->recordMovement($manager, $branch, $rice, [
        'type' => 'waste', 'quantity_milli' => 6_000_000, 'reason' => 'spoiled',
        'idempotency_key' => 'ret2-waste',
    ]);
    $return = app(StockActions::class)->recordSupplierReturn($manager, $receipt->lines->sole(), [
        'quantity_milli' => 6_000_000, 'reason' => 'quality claim', 'idempotency_key' => 'ret-2',
    ]);
    expect($return->physical_milli)->toBe(4_000_000)
        ->and($return->consumed_milli)->toBe(2_000_000)
        ->and($return->credit_amount_paisa)->toBe(27_600)
        ->and($return->physical_value_paisa)->toBe(18_400)
        ->and($return->variance_value_paisa)->toBe(9_200)
        ->and(StockBatch::query()->sole()->remaining_milli)->toBe(0)
        ->and(StockBatch::query()->sole()->status)->toBe('depleted')
        ->and(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(27_600);
    $physical = StockMovement::query()->where('type', 'return')->sole();
    $variance = StockMovement::query()->where('type', 'valuation_adjustment')->sole();
    expect($physical->quantity_milli)->toBe(-4_000_000)
        ->and($physical->cost_paisa)->toBe(-18_400)
        ->and($variance->quantity_milli)->toBe(0)
        ->and($variance->cost_paisa)->toBe(-9_200)
        ->and($variance->reason)->toBe('supplier_return_consumed')
        ->and($variance->reference_id)->toBe($return->id);
    // Consumed allocations are untouched: waste still stands.
    expect((int) StockMovement::query()->where('type', 'waste')->sum('cost_paisa'))->toBe(-27_600);
});

test('supplier return rounding: cumulative credit reconciles and variance absorbs the paisa', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $po = app(StockActions::class)->createPurchaseOrder($manager, $branch, $supplier, [
        ['ingredient_id' => $rice->id, 'ordered_milli' => 3_000, 'unit_price_micro' => 666_667],
    ], ['idempotency_key' => 'po-ret-round']);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-ret-round-order']);
    $receipt = purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 3_000],
    ]);
    // Batch 3 units / 2 paisa. Waste 1 (cost 1), return 1
    // physical (cumulative take cost 0) credited 1: the paisa
    // difference is a variance, never stranded.
    app(StockActions::class)->recordMovement($manager, $branch, $rice, [
        'type' => 'waste', 'quantity_milli' => 1_000, 'reason' => 'dropped',
        'idempotency_key' => 'ret-round-waste',
    ]);
    $first = app(StockActions::class)->recordSupplierReturn($manager, $receipt->lines->sole(), [
        'quantity_milli' => 1_000, 'reason' => 'claim', 'idempotency_key' => 'ret-round-1',
    ]);
    expect($first->credit_amount_paisa)->toBe(1)
        ->and($first->physical_value_paisa)->toBe(0)
        ->and($first->variance_value_paisa)->toBe(1);
    // Return the last unit: cumulative credit stays 1 (2 of 3
    // units = 1 paisa), physical value 1, variance -1.
    $second = app(StockActions::class)->recordSupplierReturn($manager, $receipt->lines->sole(), [
        'quantity_milli' => 1_000, 'reason' => 'claim', 'idempotency_key' => 'ret-round-2',
    ]);
    expect($second->credit_amount_paisa)->toBe(0)
        ->and($second->physical_value_paisa)->toBe(1)
        ->and($second->variance_value_paisa)->toBe(-1)
        ->and(StockBatch::query()->sole()->remaining_milli)->toBe(0)
        ->and(StockBatch::query()->sole()->allocated_value_paisa)->toBe(2)
        ->and(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(1);
    // Net: waste 1 - variance 1 + variance 1 = 1 consumption,
    // credit 1, batch 2 reconciles exactly.
    expect((int) StockMovement::query()->sum('cost_paisa'))->toBe(0);
});

test('credit application is capped by outstanding credit and payable, and reverses by entry', function () {
    [, $branch, $manager, $cashier, $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-cred-order']);
    purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 8_000_000, 'damaged_milli' => 2_000_000],
    ]);
    $grant = SupplierCreditLedgerEntry::query()->sole();
    expect(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(9_200);

    expect(fn () => app(StockActions::class)->applySupplierCredit($cashier, $po, [
        'amount_paisa' => 100, 'idempotency_key' => 'cred-cashier',
    ]))->toThrow(AuthorizationException::class);
    // Cannot exceed the outstanding credit (the payable cap
    // itself is proven where the balance exceeds the PO total
    // in the derived-payable test below).
    expect(fn () => app(StockActions::class)->applySupplierCredit($manager, $po, [
        'amount_paisa' => 9_201, 'idempotency_key' => 'cred-over-balance',
    ]))->toThrow(ValidationException::class);

    $applied = app(StockActions::class)->applySupplierCredit($manager, $po, [
        'amount_paisa' => 4_000, 'idempotency_key' => 'cred-apply-1',
    ]);
    expect($applied->entry_type)->toBe('credit_applied')
        ->and($applied->source_type)->toBe('purchase_order')
        ->and($applied->source_id)->toBe($po->id)
        ->and($applied->payable_amount_paisa)->toBe(46_000)
        ->and($applied->actor_membership_id)->toBe($manager->id)
        ->and(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(5_200);
    // Replay posts once; slices cannot exceed the balance.
    expect(app(StockActions::class)->applySupplierCredit($manager, $po, [
        'amount_paisa' => 4_000, 'idempotency_key' => 'cred-apply-1',
    ])->id)->toBe($applied->id);
    expect(fn () => app(StockActions::class)->applySupplierCredit($manager, $po, [
        'amount_paisa' => 5_201, 'idempotency_key' => 'cred-apply-over',
    ]))->toThrow(ValidationException::class);
    app(StockActions::class)->applySupplierCredit($manager, $po, [
        'amount_paisa' => 1_000, 'idempotency_key' => 'cred-apply-2',
    ]);
    expect(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(4_200);

    // Partial reversal of an application restores balance and
    // payable capacity; replay posts once.
    $reversal = app(StockActions::class)->reverseSupplierCredit($manager, $applied, [
        'amount_paisa' => 500, 'reason' => 'payment bounced', 'idempotency_key' => 'cred-rev-1',
    ]);
    expect($reversal->entry_type)->toBe('credit_reversed')
        ->and($reversal->reversal_of_id)->toBe($applied->id)
        ->and(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(4_700);
    expect(app(StockActions::class)->reverseSupplierCredit($manager, $applied, [
        'amount_paisa' => 500, 'reason' => 'payment bounced', 'idempotency_key' => 'cred-rev-1',
    ])->id)->toBe($reversal->id)
        ->and(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(4_700);
    app(StockActions::class)->applySupplierCredit($manager, $po, [
        'amount_paisa' => 500, 'idempotency_key' => 'cred-apply-3',
    ]);
    expect(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(4_200);
    // Reversals cannot exceed the unreversed remainder, and a
    // reversal itself cannot be reversed.
    expect(fn () => app(StockActions::class)->reverseSupplierCredit($manager, $applied, [
        'amount_paisa' => 3_501, 'reason' => 'too much', 'idempotency_key' => 'cred-rev-over',
    ]))->toThrow(ValidationException::class);
    expect(fn () => app(StockActions::class)->reverseSupplierCredit($manager, $reversal, [
        'reason' => 'undo undo', 'idempotency_key' => 'cred-rev-rev',
    ]))->toThrow(ValidationException::class);
    // Reversing a grant subtracts, but never below zero
    // outstanding while part of the credit is applied.
    expect(fn () => app(StockActions::class)->reverseSupplierCredit($manager, $grant, [
        'amount_paisa' => 4_201, 'reason' => 'claim denied', 'idempotency_key' => 'cred-rev-grant-over',
    ]))->toThrow(ValidationException::class);
    app(StockActions::class)->reverseSupplierCredit($manager, $grant, [
        'amount_paisa' => 1_000, 'reason' => 'claim denied', 'idempotency_key' => 'cred-rev-grant',
    ]);
    expect(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(3_200);
});

test('supplier returns are append-only evidence and migration 000036 rollback is populated-safe', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-ret3-order']);
    $receipt = purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 10_000_000],
    ]);
    $return = app(StockActions::class)->recordSupplierReturn($manager, $receipt->lines->sole(), [
        'quantity_milli' => 1_000_000, 'reason' => 'claim', 'idempotency_key' => 'ret-3',
    ]);
    expect(fn () => $return->update(['quantity_milli' => 1]))->toThrow(RuntimeException::class)
        ->and(fn () => $return->delete())->toThrow(RuntimeException::class);
    $bulk = fn (callable $work) => expect(fn () => DB::transaction($work))->toThrow(Exception::class);
    $bulk(fn () => DB::table('supplier_returns')->where('id', $return->id)->update(['quantity_milli' => 1]));
    $bulk(fn () => DB::table('supplier_returns')->where('id', $return->id)->delete());

    $migration = require database_path('migrations/2026_12_31_000036_supplier_returns_and_credit_application.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(Schema::hasTable('supplier_returns'))->toBeTrue()
        ->and(app(StockActions::class)->supplierCreditBalancePaisa($supplier))->toBe(4_600);
});

test('migration 000036 rollback succeeds empty and re-applies', function () {
    purchasingWorld();
    $migration = require database_path('migrations/2026_12_31_000036_supplier_returns_and_credit_application.php');
    $migration->down();
    expect(Schema::hasTable('supplier_returns'))->toBeFalse()
        ->and(Schema::hasColumn('supplier_credit_ledger', 'reversal_of_id'))->toBeFalse()
        ->and(Schema::hasColumn('supplier_credit_ledger', 'actor_membership_id'))->toBeFalse();
    $migration->up();
    expect(Schema::hasTable('supplier_returns'))->toBeTrue()
        ->and(Schema::hasColumn('supplier_credit_ledger', 'reversal_of_id'))->toBeTrue()
        ->and(Schema::hasColumn('supplier_credit_ledger', 'actor_membership_id'))->toBeTrue();
});

test('return siblings: transferred stock and damaged-only lines reject; inactive supplier still settles; alert opens', function () {
    [$tenant, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $banani = $tenant->branches()->create(['name' => 'Banani', 'slug' => 'banani', 'is_active' => true]);
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-ret4-order']);
    $receipt = purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 8_000_000, 'damaged_milli' => 2_000_000],
    ]);
    $receiptLine = $receipt->lines->sole();

    // Transfer 6 of the 8 kg on hand to Banani: that stock is
    // neither on hand here nor consumed, so returning more
    // than the 2 kg left rejects whole.
    $transfer = app(StockActions::class)->requestStockTransfer($manager, $branch, $banani, [$rice->id => 6_000_000], [
        'idempotency_key' => 'ret4-transfer-request',
    ]);
    app(StockActions::class)->approveStockTransfer($manager, $transfer, ['idempotency_key' => 'ret4-transfer-approve']);
    expect(fn () => app(StockActions::class)->recordSupplierReturn($manager, $receiptLine, [
        'quantity_milli' => 3_000_000, 'reason' => 'claim', 'idempotency_key' => 'ret-4-over',
    ]))->toThrow(ValidationException::class);
    expect(StockBatch::query()->where('branch_id', $branch->id)->sole()->remaining_milli)->toBe(2_000_000)
        ->and($po->fresh()->lines->sole()->returned_milli)->toBe(0);

    // A damaged-only receipt line has no batch to return.
    $po2 = purchasingOrder($manager, $branch, $supplier, $rice);
    app(StockActions::class)->orderPurchaseOrder($manager, $po2, ['idempotency_key' => 'po-ret5-order']);
    $damagedOnly = purchasingReceive($manager, $po2, [
        ['purchase_order_line_id' => $po2->lines->sole()->id, 'damaged_milli' => 1_000_000],
    ]);
    expect(fn () => app(StockActions::class)->recordSupplierReturn($manager, $damagedOnly->lines->sole(), [
        'quantity_milli' => 1_000_000, 'reason' => 'claim', 'idempotency_key' => 'ret-5',
    ]))->toThrow(ValidationException::class);

    // Cross-tenant actor cannot return or apply credit.
    $otherManager = TenantMembership::factory()->create(['role' => 'manager']);
    expect(fn () => app(StockActions::class)->recordSupplierReturn($otherManager, $receiptLine, [
        'quantity_milli' => 1_000_000, 'reason' => 'claim', 'idempotency_key' => 'ret-cross',
    ]))->toThrow(AuthorizationException::class);
    expect(fn () => app(StockActions::class)->applySupplierCredit($otherManager, $po, [
        'amount_paisa' => 100, 'idempotency_key' => 'cred-cross',
    ]))->toThrow(AuthorizationException::class);

    // Inactive supplier takes no new orders, but existing
    // returns/credit still settle. Returning the last 2 kg
    // crosses the reorder point and opens the alert.
    app(StockActions::class)->setReorderPoint($manager, $branch, $rice, 1_000_000);
    app(StockActions::class)->setSupplierActive($manager, $supplier, false);
    $return = app(StockActions::class)->recordSupplierReturn($manager, $receiptLine, [
        'quantity_milli' => 2_000_000, 'reason' => 'claim', 'idempotency_key' => 'ret-4',
    ]);
    expect($return->physical_milli)->toBe(2_000_000)
        ->and(DB::table('stock_alerts')->where('branch_id', $branch->id)->where('status', 'open')->count())->toBe(1);
    $applied = app(StockActions::class)->applySupplierCredit($manager, $po, [
        'amount_paisa' => 1_000, 'idempotency_key' => 'cred-inactive',
    ]);
    expect($applied->entry_type)->toBe('credit_applied');
});

test('credit payable is derived from an ordered PO, ledger entries carry actor, internal keys are reserved', function () {
    [$tenant, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $actions = app(StockActions::class);

    // Grant 50,600 paisa of credit: damaged 9,200 + return of
    // the accepted 8 kg (36,800) on PO1, plus a 1 kg return
    // (4,600) on PO2. PO2's gross payable is its immutable
    // line total, 46,000 — less than the outstanding credit.
    $po1 = purchasingOrder($manager, $branch, $supplier, $rice);
    $actions->orderPurchaseOrder($manager, $po1, ['idempotency_key' => 'po-derived-1-order']);
    $receipt1 = purchasingReceive($manager, $po1, [
        ['purchase_order_line_id' => $po1->lines->sole()->id, 'accepted_milli' => 8_000_000, 'damaged_milli' => 2_000_000],
    ]);
    $actions->recordSupplierReturn($manager, $receipt1->lines->sole(), [
        'quantity_milli' => 8_000_000, 'reason' => 'claim', 'idempotency_key' => 'ret-derived-1',
    ]);
    $po2 = purchasingOrder($manager, $branch, $supplier, $rice, ['supplier_invoice_no' => 'INV-DERIVED']);
    $actions->orderPurchaseOrder($manager, $po2, ['idempotency_key' => 'po-derived-2-order']);
    $receipt2 = purchasingReceive($manager, $po2, [
        ['purchase_order_line_id' => $po2->lines->sole()->id, 'accepted_milli' => 10_000_000],
    ]);
    $actions->recordSupplierReturn($manager, $receipt2->lines->sole(), [
        'quantity_milli' => 1_000_000, 'reason' => 'claim', 'idempotency_key' => 'ret-derived-2',
    ]);
    expect($actions->supplierCreditBalancePaisa($supplier))->toBe(50_600)
        ->and(SupplierCreditLedgerEntry::query()->pluck('actor_membership_id')->unique()->all())
        ->toBe([$manager->id]);

    // A draft or cancelled PO is not a payable, however large
    // a caller-declared amount might claim it to be.
    $draft = purchasingOrder($manager, $branch, $supplier, $rice);
    expect(fn () => $actions->applySupplierCredit($manager, $draft, [
        'amount_paisa' => 1_000, 'idempotency_key' => 'cred-derived-draft',
    ]))->toThrow(ValidationException::class);
    $cancelled = purchasingOrder($manager, $branch, $supplier, $rice);
    $actions->orderPurchaseOrder($manager, $cancelled, ['idempotency_key' => 'po-derived-cancel-order']);
    $actions->cancelPurchaseOrder($manager, $cancelled, ['idempotency_key' => 'po-derived-cancel']);
    expect(fn () => $actions->applySupplierCredit($manager, $cancelled, [
        'amount_paisa' => 1_000, 'idempotency_key' => 'cred-derived-cancelled',
    ]))->toThrow(ValidationException::class);

    // Branch-assigned manager of another branch cannot apply
    // credit against this branch's payable.
    $otherBranch = $tenant->branches()->create(['name' => 'Other', 'slug' => 'other', 'is_active' => true]);
    $pinned = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'manager', 'branch_id' => $otherBranch->id,
    ]);
    expect(fn () => $actions->applySupplierCredit($pinned, $po2, [
        'amount_paisa' => 1_000, 'idempotency_key' => 'cred-derived-pinned',
    ]))->toThrow(AuthorizationException::class);

    // The cap is the PO total derived from its snapshots, not
    // a caller-declared figure: 46,001 rejects despite the
    // 50,600 balance, 46,000 lands with derived evidence, and
    // one more paisa exceeds the cumulative payable.
    expect(fn () => $actions->applySupplierCredit($manager, $po2, [
        'amount_paisa' => 46_001, 'idempotency_key' => 'cred-derived-over',
    ]))->toThrow(ValidationException::class);
    $applied = $actions->applySupplierCredit($manager, $po2, [
        'amount_paisa' => 46_000, 'idempotency_key' => 'cred-derived-apply',
    ]);
    expect($applied->source_type)->toBe('purchase_order')
        ->and($applied->source_id)->toBe($po2->id)
        ->and($applied->payable_reference)->toBe('INV-DERIVED')
        ->and($applied->payable_amount_paisa)->toBe(46_000)
        ->and($applied->actor_membership_id)->toBe($manager->id)
        ->and($actions->supplierCreditBalancePaisa($supplier))->toBe(4_600);
    expect(fn () => $actions->applySupplierCredit($manager, $po2, [
        'amount_paisa' => 1, 'idempotency_key' => 'cred-derived-one-more',
    ]))->toThrow(ValidationException::class);

    // Reversal carries its actor too, and deleting the
    // membership afterwards keeps the historical attribution.
    $reversal = $actions->reverseSupplierCredit($manager, $applied, [
        'amount_paisa' => 46_000, 'reason' => 'settled in cash', 'idempotency_key' => 'cred-derived-reverse',
    ]);
    expect($reversal->actor_membership_id)->toBe($manager->id);
    $manager->delete();
    expect(SupplierCreditLedgerEntry::query()->whereNotNull('actor_membership_id')->count())
        ->toBe(SupplierCreditLedgerEntry::query()->count());

    // Internal credit-grant keys live in a reserved namespace:
    // external callers cannot claim one and block a future
    // grant insert, under any of the internal prefixes.
    foreach (['internal:supplier-return-credit:1', 'supplier-return-credit:1', 'damaged-credit:goods-receipt-line:1'] as $key) {
        expect(fn () => $actions->createSupplier($manager, [
            'name' => 'Squatter', 'idempotency_key' => $key,
        ]))->toThrow(ValidationException::class);
    }
    expect(SupplierCreditLedgerEntry::query()
        ->where('entry_type', 'credit_grant')
        ->pluck('idempotency_key')
        ->every(fn (string $key) => str_starts_with($key, 'internal:')))->toBeTrue();
});

test('an ordered PO with net applied credit cannot be cancelled until the application reverses', function () {
    [, $branch, $manager, , $rice, $supplier] = purchasingWorld();
    $actions = app(StockActions::class);
    $po1 = purchasingOrder($manager, $branch, $supplier, $rice);
    $actions->orderPurchaseOrder($manager, $po1, ['idempotency_key' => 'po-cancel-guard-1-order']);
    purchasingReceive($manager, $po1, [
        ['purchase_order_line_id' => $po1->lines->sole()->id, 'accepted_milli' => 8_000_000, 'damaged_milli' => 2_000_000],
    ]);

    $future = purchasingOrder($manager, $branch, $supplier, $rice);
    $actions->orderPurchaseOrder($manager, $future, ['idempotency_key' => 'po-cancel-guard-2-order']);
    $applied = $actions->applySupplierCredit($manager, $future, [
        'amount_paisa' => 5_000, 'idempotency_key' => 'cred-cancel-guard-apply',
    ]);
    expect(fn () => $actions->cancelPurchaseOrder($manager, $future, [
        'idempotency_key' => 'po-cancel-guard-cancel',
    ]))->toThrow(ValidationException::class);
    expect($future->fresh()->status)->toBe('ordered');

    $actions->reverseSupplierCredit($manager, $applied, [
        'reason' => 'order abandoned', 'idempotency_key' => 'cred-cancel-guard-reverse',
    ]);
    expect($actions->cancelPurchaseOrder($manager, $future, [
        'idempotency_key' => 'po-cancel-guard-cancel-2',
    ])->status)->toBe('cancelled');
    // Exact replay of the reversed application still returns
    // the original entry instead of re-deciding on the
    // now-cancelled payable.
    expect($actions->applySupplierCredit($manager, $future, [
        'amount_paisa' => 5_000, 'idempotency_key' => 'cred-cancel-guard-apply',
    ])->id)->toBe($applied->id);
});

test('credit reversal is branch-authorised by the entry source branch', function () {
    [$tenant, $branch, $manager, $cashier, $rice, $supplier] = purchasingWorld();
    $actions = app(StockActions::class);
    $po = purchasingOrder($manager, $branch, $supplier, $rice);
    $actions->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-rev-branch-order']);
    $receipt = purchasingReceive($manager, $po, [
        ['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_milli' => 8_000_000, 'damaged_milli' => 2_000_000],
    ]);
    $actions->recordSupplierReturn($manager, $receipt->lines->sole(), [
        'quantity_milli' => 1_000_000, 'reason' => 'claim', 'idempotency_key' => 'ret-rev-branch',
    ]);
    $applied = $actions->applySupplierCredit($manager, $po, [
        'amount_paisa' => 4_000, 'idempotency_key' => 'cred-rev-branch-apply',
    ]);
    $damagedGrant = SupplierCreditLedgerEntry::query()->where('source_type', 'goods_receipt_line')->sole();
    $returnGrant = SupplierCreditLedgerEntry::query()->where('source_type', 'supplier_return')->sole();
    expect($actions->supplierCreditBalancePaisa($supplier))->toBe(9_800);

    // A manager pinned to another branch cannot reverse any
    // entry sourced from this branch: not the damaged grant
    // (receipt line), not the return grant, not the
    // application (payable PO). Nothing posts.
    $otherBranch = $tenant->branches()->create(['name' => 'Other', 'slug' => 'other-rev', 'is_active' => true]);
    $pinnedOther = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'manager', 'branch_id' => $otherBranch->id,
    ]);
    foreach ([$damagedGrant, $returnGrant, $applied] as $i => $entry) {
        expect(fn () => $actions->reverseSupplierCredit($pinnedOther, $entry, [
            'amount_paisa' => 100, 'reason' => 'not my branch', 'idempotency_key' => 'cred-rev-branch-other-'.$i,
        ]))->toThrow(AuthorizationException::class);
    }
    // Cross-tenant and wrong-role actors stay denied too.
    $otherManager = TenantMembership::factory()->create(['role' => 'manager']);
    expect(fn () => $actions->reverseSupplierCredit($otherManager, $applied, [
        'amount_paisa' => 100, 'reason' => 'cross', 'idempotency_key' => 'cred-rev-branch-cross',
    ]))->toThrow(AuthorizationException::class);
    expect(fn () => $actions->reverseSupplierCredit($cashier, $applied, [
        'amount_paisa' => 100, 'reason' => 'cashier', 'idempotency_key' => 'cred-rev-branch-cashier',
    ]))->toThrow(AuthorizationException::class);
    expect(SupplierCreditLedgerEntry::query()->where('entry_type', 'credit_reversed')->count())->toBe(0)
        ->and($actions->supplierCreditBalancePaisa($supplier))->toBe(9_800);

    // A manager pinned to the source branch can reverse, and
    // the other-branch manager cannot replay that reversal
    // key to read the entry back.
    $pinnedSame = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'manager', 'branch_id' => $branch->id,
    ]);
    $reversal = $actions->reverseSupplierCredit($pinnedSame, $applied, [
        'amount_paisa' => 500, 'reason' => 'settled in cash', 'idempotency_key' => 'cred-rev-branch-same',
    ]);
    expect($reversal->actor_membership_id)->toBe($pinnedSame->id)
        ->and($actions->supplierCreditBalancePaisa($supplier))->toBe(10_300);
    expect(fn () => $actions->reverseSupplierCredit($pinnedOther, $applied, [
        'amount_paisa' => 500, 'reason' => 'settled in cash', 'idempotency_key' => 'cred-rev-branch-same',
    ]))->toThrow(AuthorizationException::class);
    expect($actions->reverseSupplierCredit($pinnedSame, $applied, [
        'amount_paisa' => 500, 'reason' => 'settled in cash', 'idempotency_key' => 'cred-rev-branch-same',
    ])->id)->toBe($reversal->id);
});
