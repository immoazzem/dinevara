<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Actions\CashActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Tenancy\TenantSettings;
use App\Support\BusinessDate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function splitOrder($branch, $biryani, $kebab, $session): void
{
    app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 2],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
}

function assertReconciles(Invoice $invoice, string $vatMode): void
{
    $expected = $invoice->subtotal_minor - $invoice->discount_minor + $invoice->service_charge_minor
        + ($vatMode === 'inclusive' ? 0 : $invoice->vat_minor);
    expect($invoice->total_minor)->toBe($expected)
        ->and((int) $invoice->lines->sum('line_total_minor'))->toBe($invoice->subtotal_minor)
        ->and((int) $invoice->lines->sum('discount_minor'))->toBe($invoice->discount_minor)
        ->and((int) $invoice->lines->sum('vat_minor'))->toBe($invoice->vat_minor);
}

test('even split allocates every component and reconciles per invoice', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'exclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    splitOrder($branch, $biryani, $kebab, $session);

    // Whole bill: subtotal 94000, 10% discount 9400, service 4230, VAT 4442 (rounded), total 93272.
    $invoices = app(BillingActions::class)->splitEvenly($session, 3, discountBp: 1000);

    foreach ($invoices as $invoice) {
        assertReconciles($invoice->fresh('lines'), 'exclusive');
        expect($invoice->subtotal_minor)->toBeLessThan(94000);
    }
    expect(collect($invoices)->sum('subtotal_minor'))->toBe(94000)
        ->and(collect($invoices)->sum('discount_minor'))->toBe(9400)
        ->and(collect($invoices)->sum('service_charge_minor'))->toBe(4230)
        ->and(collect($invoices)->sum('vat_minor'))->toBe(4442)
        ->and(collect($invoices)->sum('total_minor'))->toBe(93272);
});

test('even split with inclusive VAT reconciles and sums exactly', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'inclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    splitOrder($branch, $biryani, $kebab, $session);

    $invoices = app(BillingActions::class)->splitEvenly($session, 2);

    foreach ($invoices as $invoice) {
        assertReconciles($invoice->fresh('lines'), 'inclusive');
    }
    expect(collect($invoices)->sum('subtotal_minor'))->toBe(94000)
        ->and(collect($invoices)->sum('total_minor'))->toBe(94000)
        ->and(collect($invoices)->sum('vat_minor'))->toBe(4476); // 94000*500/10500 = 4476.19
});

test('even split rounding is deterministic with odd paisa', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);

    $invoices = app(BillingActions::class)->splitEvenly($session, 3);

    expect(array_map(fn (Invoice $i) => $i->total_minor, $invoices))->toBe([9334, 9333, 9333])
        ->and(array_map(fn (Invoice $i) => $i->subtotal_minor, $invoices))->toBe([9334, 9333, 9333]);
});

test('split by items applies a fixed discount once across the whole bill', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    [$a, $b] = $order->items->pluck('id')->all();

    $invoices = app(BillingActions::class)->splitByItems($session, [[$a], [$b]], discountMinor: 10000);

    // 10000 fixed discount once: allocated 28000:38000 -> 4242 / 5758.
    expect(collect($invoices)->sum('discount_minor'))->toBe(10000)
        ->and($invoices[0]->discount_minor)->toBe(4242)
        ->and($invoices[1]->discount_minor)->toBe(5758)
        ->and(collect($invoices)->sum('total_minor'))->toBe(56000);
    foreach ($invoices as $invoice) {
        assertReconciles($invoice->fresh('lines'), 'exclusive');
    }
});

test('split by items rejects duplicate, missing and empty groups', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    [$a, $b] = $order->items->pluck('id')->all();
    $billing = app(BillingActions::class);

    expect(fn () => $billing->splitByItems($session, [[$a, $b], [$b]]))->toThrow(ValidationException::class)
        ->and(fn () => $billing->splitByItems($session, [[$a]]))->toThrow(ValidationException::class)
        ->and(fn () => $billing->splitByItems($session, [[$a, $b], []]))->toThrow(ValidationException::class)
        ->and(fn () => $billing->splitByItems($session, []))->toThrow(ValidationException::class)
        ->and(Invoice::query()->count())->toBe(0);
});

test('z-report counts split components once, equal to the original bill', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'exclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    splitOrder($branch, $biryani, $kebab, $session);

    $invoices = app(BillingActions::class)->splitEvenly($session, 3, discountBp: 1000);
    foreach ($invoices as $invoice) {
        app(BillingActions::class)->recordPayment($branch, 'bkash', $invoice->total_minor, [$invoice->id => $invoice->total_minor], (string) Str::uuid());
    }

    $report = app(CashActions::class)->zReport($branch->id, BusinessDate::forBranch($branch), cashManager($tenant, $branch));

    expect($report['gross_subtotal_minor'])->toBe(94000)
        ->and($report['discounts_minor'])->toBe(9400)
        ->and($report['service_charge_minor'])->toBe(4230)
        ->and($report['vat_minor'])->toBe(4442)
        ->and($report['net_total_minor'])->toBe(93272)
        ->and($report['collected_minor'])->toBe(93272);
});

test('split receipts show only their share components', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    splitOrder($branch, $biryani, $kebab, $session);

    $invoices = app(BillingActions::class)->splitEvenly($session, 2);
    $html = view('print.receipt', ['invoice' => $invoices[0]->load('lines', 'allocations.payment')])->render();

    expect($html)->toContain('Chicken Biryani')
        ->and($html)->toContain('470.00') // share subtotal 47000
        ->and($html)->not->toContain('940.00');
});

test('even split shares differ by at most one paisa across multiple lines', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    // MH's example: 280.00 + 350.00 = 630.00 between three guests
    // must be 210.00 / 210.00 / 210.00, not 210.01 / 210.00 / 209.99.
    $beef = Product::factory()->create([
        'tenant_id' => $biryani->tenant_id,
        'category_id' => $biryani->category_id,
        'name_en' => 'Beef Biryani',
        'name_bn' => 'বিফ বিরিয়ানি',
        'price_minor' => 35000,
    ]);
    app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $beef->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);

    $invoices = app(BillingActions::class)->splitEvenly($session, 3);

    expect(array_map(fn (Invoice $i) => $i->total_minor, $invoices))->toBe([21000, 21000, 21000])
        ->and(array_map(fn (Invoice $i) => $i->subtotal_minor, $invoices))->toBe([21000, 21000, 21000]);
    foreach ($invoices as $invoice) {
        assertReconciles($invoice->fresh('lines'), 'exclusive');
    }
});

test('even split keeps payable spread within one paisa with discount, service and VAT', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'exclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    splitOrder($branch, $biryani, $kebab, $session);

    $invoices = app(BillingActions::class)->splitEvenly($session, 3, discountBp: 1000);

    $totals = array_map(fn (Invoice $i) => $i->total_minor, $invoices);
    expect(max($totals) - min($totals))->toBeLessThanOrEqual(1)
        ->and(collect($invoices)->sum('subtotal_minor'))->toBe(94000)
        ->and(collect($invoices)->sum('discount_minor'))->toBe(9400)
        ->and(collect($invoices)->sum('service_charge_minor'))->toBe(4230)
        ->and(collect($invoices)->sum('vat_minor'))->toBe(4442)
        ->and(collect($invoices)->sum('total_minor'))->toBe(93272);
    foreach ($invoices as $invoice) {
        assertReconciles($invoice->fresh('lines'), 'exclusive');
    }
});

test('even split keeps payable spread within one paisa with inclusive VAT', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'inclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    splitOrder($branch, $biryani, $kebab, $session);

    $invoices = app(BillingActions::class)->splitEvenly($session, 4, discountBp: 700);

    $totals = array_map(fn (Invoice $i) => $i->total_minor, $invoices);
    expect(max($totals) - min($totals))->toBeLessThanOrEqual(1)
        ->and(collect($invoices)->sum('subtotal_minor'))->toBe(94000);
    foreach ($invoices as $invoice) {
        assertReconciles($invoice->fresh('lines'), 'inclusive');
    }
});
