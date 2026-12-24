<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Payment;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Livewire\OnlineOrdersBoard;
use App\Modules\Ordering\Livewire\OnlineTracking;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * QA round 6 (2026-12-24): online cash collection lock
 * inversion, loyalty net-spend after additional refunds,
 * mixed VAT-mode tracking display, and the mixed-order /
 * partially-covered even-split fixture from round 5.
 */
test('p1 online cash collection is one cash-first action, idempotent and balance-revalidated', function () {
    [$tenant, $branch] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    app(TenantContext::class)->setBranch($branch);
    $item100 = qa4Product($tenant, 'Collect Hundred', 10000);
    $order = qa5OnlineOrder($branch, $item100);
    serveAllItems($order);
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForOrder($order);
    qa4PayAmount($branch, $invoice, 4000);
    qa4Refund($tenant, $branch, $invoice, 4000);
    expect($invoice->fresh()->balance_minor_cache)->toBe(6000);

    // The aggregate collection lives in BillingActions so the
    // cash session is the FIRST lock (board wrapper used to lock
    // invoice/order first, inverting POS cash-first hierarchy).
    $key = 'online-cash:'.$order->id.':'.Str::uuid();
    $collected = $billing->collectCashForOrder($branch, $order, null, $key);
    expect($collected)->toBe(6000)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0);

    // Idempotent retry with the same key reports the original
    // collection and never double-collects.
    expect($billing->collectCashForOrder($branch, $order, null, $key))->toBe(6000)
        ->and(Payment::query()->where('idempotency_key', $key)->count())->toBe(1);

    // A fresh attempt revalidates balances under lock: nothing
    // outstanding, nothing collected.
    expect($billing->collectCashForOrder($branch, $order))->toBe(0);

    // Board entry point still works end to end.
    Livewire::test(OnlineOrdersBoard::class)
        ->call('collectCash', $order->id)
        ->assertSet('notice', 'Nothing to collect on this order.');
});

test('p2 loyalty additional refund reconciles to net-spend target in both sequences', function () {
    [$tenant, $branch] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $item1000 = qa4Product($tenant, 'Loyalty Thousand', 100000);
    $billing = app(BillingActions::class);

    // Sequence 1: pay 400, refund 400, collect 600 (earn 6),
    // then refund another 100 → net spend 500 → 5 points.
    $customer1 = Customer::create(['tenant_id' => $tenant->id, 'name' => 'One', 'phone' => '01711111111']);
    $order1 = qa5OnlineOrder($branch, $item1000, customer: $customer1);
    $invoice1 = $billing->issueForOrder($order1);
    qa4PayAmount($branch, $invoice1, 40000);
    qa4Refund($tenant, $branch, $invoice1, 40000);
    qa4PayAmount($branch, $invoice1, 60000);
    expect((int) LoyaltyTransaction::query()->where('customer_id', $customer1->id)->sum('points_delta'))->toBe(6);
    qa4Refund($tenant, $branch, $invoice1, 10000);

    // Sequence 2: pay 1000 (earn 10), refund 500 → net 500 → 5.
    $customer2 = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Two', 'phone' => '01722222222']);
    $order2 = qa5OnlineOrder($branch, $item1000, customer: $customer2);
    $invoice2 = $billing->issueForOrder($order2);
    qa4PayAmount($branch, $invoice2, 100000);
    qa4Refund($tenant, $branch, $invoice2, 50000);

    foreach ([$customer1, $customer2] as $customer) {
        $net = (int) LoyaltyTransaction::query()->where('customer_id', $customer->id)->sum('points_delta');
        expect($net)->toBe(5)
            ->and($customer->fresh()->loyalty_points_cache)->toBe(5);
    }

    // Further partial refund: net 400 → 4 points, still exact.
    qa4Refund($tenant, $branch, $invoice1, 10000);
    expect((int) LoyaltyTransaction::query()->where('customer_id', $customer1->id)->sum('points_delta'))->toBe(4)
        ->and($customer1->fresh()->loyalty_points_cache)->toBe(4);
});

test('p2 loyalty threshold rounding: refunding 1 taka below a whole 100 removes the point', function () {
    [$tenant, $branch] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $item100 = qa4Product($tenant, 'Loyalty Hundred', 10000);
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Edge', 'phone' => '01733333333']);
    $order = qa5OnlineOrder($branch, $item100, customer: $customer);
    $invoice = app(BillingActions::class)->issueForOrder($order);
    qa4PayAmount($branch, $invoice, 10000);
    expect((int) LoyaltyTransaction::query()->where('customer_id', $customer->id)->sum('points_delta'))->toBe(1);

    // Net-spend policy: points exist only for whole ৳100s of
    // money the house actually keeps. Net ৳99 keeps no point.
    qa4Refund($tenant, $branch, $invoice, 100);
    expect((int) LoyaltyTransaction::query()->where('customer_id', $customer->id)->sum('points_delta'))->toBe(0)
        ->and($customer->fresh()->loyalty_points_cache)->toBe(0);
});

test('p2 mixed vat modes render separate inclusive and exclusive rows with exact math', function () {
    [$tenant, $branch, $biryani, $kebab] = billingWorld();
    qa4Settings(); // VAT 5% exclusive, service 5%
    app(TenantContext::class)->setBranch($branch);
    $order = qa5OnlineOrder($branch, $biryani);
    serveAllItems($order);
    $billing = app(BillingActions::class);

    // Historical share under exclusive VAT, then settings flip
    // to inclusive before the new item is billed (policy A).
    $first = $billing->issueForOrder($order, discountBp: 1000);
    expect($first->vat_mode_snapshot)->toBe('exclusive')
        ->and($first->vat_minor)->toBe(1323)
        ->and($first->total_minor)->toBe(27783);
    $billing->voidInvoice($first, 'Add item', hardeningManager($tenant, $branch));

    app(TenantSettings::class)->set('billing.vat_mode', 'inclusive');
    OrderItem::create([
        'tenant_id' => $tenant->id, 'order_id' => $order->id, 'product_id' => $kebab->id,
        'name_snapshot_en' => $kebab->name_en, 'name_snapshot_bn' => $kebab->name_bn ?? $kebab->name_en,
        'unit_price_minor_snapshot' => 38000, 'qty' => 1, 'line_total_minor' => 38000,
        'fulfilment_status' => 'served', 'station' => 'grill', 'served_at' => now(),
    ]);
    $issued = $billing->issueForOrderInvoices($order->fresh());
    expect($issued)->toHaveCount(2)
        ->and($issued[0]->vat_mode_snapshot)->toBe('exclusive')
        ->and($issued[0]->total_minor)->toBe(27783)
        ->and($issued[1]->vat_mode_snapshot)->toBe('inclusive')
        ->and($issued[1]->vat_minor)->toBe(1900)
        ->and($issued[1]->total_minor)->toBe(39900);

    // Tracking splits VAT by mode: exclusive row carries the +
    // prefix, inclusive row is labelled included without it,
    // and the grand total is the snapshot sum, untouched.
    Livewire::test(OnlineTracking::class, ['tenant' => $tenant->slug, 'token' => $order->tracking_token])
        ->assertSeeHtml('data-kind="vat-exclusive" data-amount="1323"')
        ->assertSeeHtml('data-kind="vat-inclusive" data-amount="1900"')
        ->assertSeeHtml('data-kind="total" data-amount="67683"')
        ->assertSee('+৳13.23')
        ->assertSee('৳19.00');
});

test('mixed-order partially-covered even split blocks blank and normal billing preserves the deal', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    qa4Settings();
    $orderA = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $orderB = app(PlaceOrder::class)->execute($branch, [['product_id' => $kebab->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh());
    serveAllItems($orderA);
    serveAllItems($orderB);
    $billing = app(BillingActions::class);

    // Even split of the discounted mixed-order bill: every item
    // is partially covered by each share.
    $shares = $billing->splitEvenly($session, 2, discountBp: 1000);
    $splitTotal = collect($shares)->sum('total_minor');
    hardeningPay($branch, $shares[0]);
    $billing->voidInvoice($shares[1], 'Guest left', hardeningManager($tenant, $branch));

    // Blank even-split of the partially-covered residual must
    // not reprice the historical share.
    expect(fn () => $billing->splitEvenly($session->fresh(), 2))
        ->toThrow(ValidationException::class, 'historical');

    // Normal billing exact-copies the voided share; live total
    // still equals the original split total to the paisa.
    $issued = $billing->issueForSessionInvoices($session->fresh());
    expect($issued)->toHaveCount(1)
        ->and($issued[0]->total_minor)->toBe($shares[1]->total_minor)
        ->and($shares[0]->fresh()->total_minor + $issued[0]->total_minor)->toBe($splitTotal);
});
