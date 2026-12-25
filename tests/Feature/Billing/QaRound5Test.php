<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Ordering\Actions\OrderActions;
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
 * QA round 5 (2026-12-24): online collection/handover/tracking
 * sibling paths, partial historical lineage, kitchen lock
 * hierarchy, and the bounded P2 correctness cases.
 */
function qa5OnlineOrder($branch, $product, int $qty = 1, ?Customer $customer = null)
{
    return app(PlaceOrder::class)->execute(
        $branch, [['product_id' => $product->id, 'qty' => $qty]], (string) Str::uuid(),
        null, null, 'online', 'takeaway', 'Guest', '+8801712345678', true, $customer,
    );
}

test('p1-1 online collect cash finds partially refunded outstanding balance and handover completes', function () {
    [$tenant, $branch] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    app(TenantContext::class)->setBranch($branch);
    $item100 = qa4Product($tenant, 'Online Hundred', 10000);
    $order = qa5OnlineOrder($branch, $item100);
    serveAllItems($order);
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForOrder($order);
    qa4PayAmount($branch, $invoice, 4000);
    qa4Refund($tenant, $branch, $invoice, 4000);
    expect($invoice->fresh()->status)->toBe('partially_refunded')
        ->and($invoice->fresh()->balance_minor_cache)->toBe(6000);

    // Board shows aggregate outstanding and collects the ৳60.
    Livewire::test(OnlineOrdersBoard::class)
        ->assertSee('Balance ৳60.00')
        ->call('collectCash', $order->id)
        ->assertSet('notice', 'Cash collected for order #'.$order->id.'.')
        ->call('complete', $order->id);

    expect($invoice->fresh()->balance_minor_cache)->toBe(0)
        ->and($order->fresh()->order_status)->toBe('completed');
});

test('p1-1 online handover aggregates paid and unpaid sibling invoices in both orders', function () {
    [$tenant, $branch, $biryani, $kebab] = billingWorld();
    qa4Settings();
    app(TenantContext::class)->setBranch($branch);
    $billing = app(BillingActions::class);

    foreach ([true, false] as $payFirst) {
        $order = qa5OnlineOrder($branch, $biryani);
        serveAllItems($order);
        // Policy A two-invoice shape on one online order.
        $first = $billing->issueForOrder($order, discountBp: 1000);
        $billing->voidInvoice($first, 'Add item', hardeningManager($tenant, $branch));
        OrderItem::create([
            'tenant_id' => $tenant->id, 'order_id' => $order->id, 'product_id' => $kebab->id,
            'name_snapshot_en' => $kebab->name_en, 'name_snapshot_bn' => $kebab->name_bn ?? $kebab->name_en,
            'unit_price_minor_snapshot' => 38000, 'qty' => 1, 'line_total_minor' => 38000,
            'fulfilment_status' => 'served', 'station' => 'grill', 'served_at' => now(),
        ]);
        $issued = $billing->issueForOrderInvoices($order->fresh());
        expect($issued)->toHaveCount(2);

        hardeningPay($branch, $payFirst ? $issued[0] : $issued[1]);
        $outstanding = $payFirst ? $issued[1]->total_minor : $issued[0]->total_minor;
        Livewire::test(OnlineOrdersBoard::class)
            ->assertSee('Balance ৳'.number_format($outstanding / 100, 2));
        Livewire::test(OnlineOrdersBoard::class)
            ->call('complete', $order->id)
            ->assertSet('notice', 'Collect payment for order #'.$order->id.' before completing it.');
        expect($order->fresh()->order_status)->not->toBe('completed');

        // Collect collects every outstanding sibling at once.
        Livewire::test(OnlineOrdersBoard::class)
            ->call('collectCash', $order->id)
            ->call('complete', $order->id);
        expect($order->fresh()->order_status)->toBe('completed')
            ->and($order->fresh()->settlement()['balance_minor'])->toBe(0);
    }
});

test('p1-1 online tracking and board show current invoice after void and reissue', function () {
    [$tenant, $branch, $biryani] = billingWorld();
    qa4Settings();
    app(TenantContext::class)->setBranch($branch);
    $order = qa5OnlineOrder($branch, $biryani);
    serveAllItems($order);
    $billing = app(BillingActions::class);
    $discounted = $billing->issueForOrder($order, discountBp: 1000);
    $billing->voidInvoice($discounted, 'Reprice', hardeningManager($tenant, $branch));
    $repriced = $billing->issueForOrder($order->fresh(), discountBp: 0);
    expect($repriced->total_minor)->not->toBe($discounted->total_minor);

    $money = fn ($minor) => '৳'.number_format($minor / 100, 2);
    Livewire::test(OnlineTracking::class, ['tenant' => $tenant->slug, 'token' => $order->tracking_token])
        ->assertSee($money($repriced->total_minor))
        ->assertDontSee($money($discounted->total_minor));
    Livewire::test(OnlineOrdersBoard::class)
        ->assertSee('Total '.$money($repriced->total_minor))
        ->assertDontSee('Total '.$money($discounted->total_minor));
});

test('p1-2 partial supersession blocks instead of silently dropping sibling discount', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    qa4Settings();
    $orderA = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $orderB = app(PlaceOrder::class)->execute($branch, [['product_id' => $kebab->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh());
    serveAllItems($orderA);
    serveAllItems($orderB);
    $billing = app(BillingActions::class);
    $original = $billing->issueForSession($session, discountBp: 1000);
    expect($original->discount_minor)->toBe(6600);
    $billing->voidInvoice($original, 'Reprice A only', hardeningManager($tenant, $branch));

    // Explicitly repricing A alone must not supersede the whole
    // historical invoice and silently strip B's discount.
    expect(fn () => $billing->issueForOrder($orderA->fresh(), discountBp: 0))
        ->toThrow(ValidationException::class, 'whole');
    expect($original->fresh()->superseded_by_invoice_id)->toBeNull()
        ->and(Invoice::query()->where('status', '!=', 'voided')->count())->toBe(0);

    // Blank session billing still preserves the whole deal.
    $reissued = $billing->issueForSession($session->fresh());
    expect($reissued->discount_minor)->toBe(6600)
        ->and($reissued->total_minor)->toBe($original->total_minor);
});

test('p1-2 deliberate whole-partition repricing still supersedes and never resurrects', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    qa4Settings();
    $orderA = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $orderB = app(PlaceOrder::class)->execute($branch, [['product_id' => $kebab->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh());
    serveAllItems($orderA);
    serveAllItems($orderB);
    $billing = app(BillingActions::class);
    $original = $billing->issueForSession($session, discountBp: 1000);
    $billing->voidInvoice($original, 'Reprice all', hardeningManager($tenant, $branch));

    $zero = $billing->issueForSession($session->fresh(), discountBp: 0);
    expect($zero->discount_minor)->toBe(0)
        ->and($original->fresh()->superseded_by_invoice_id)->toBe($zero->id);
    $billing->voidInvoice($zero, 'Again', hardeningManager($tenant, $branch));
    $blank = $billing->issueForSession($session->fresh());
    expect($blank->discount_minor)->toBe(0)
        ->and($blank->total_minor)->toBe($zero->total_minor);
});

test('p1-3 kitchen transitions reject voided items and cancelled orders', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    $ticketItems = $order->kitchenTickets->flatMap(fn ($t) => $t->items);
    $first = $ticketItems->first();
    app(OrderActions::class)->voidItem($first->orderItem()->firstOrFail(), 'Guest changed mind');

    expect(fn () => app(KitchenActions::class)->startItem($first->fresh()))
        ->toThrow(ValidationException::class, 'voided');
    expect($first->fresh()->status)->toBe('queued');

    // Cancelled order: remaining ticket is stale, not actionable.
    $second = $ticketItems->last();
    app(OrderActions::class)->cancel($order->fresh(), $order->fresh()->version, 'Walkout');
    expect(fn () => app(KitchenActions::class)->startItem($second->fresh()))
        ->toThrow(ValidationException::class, 'cancelled');
    expect($second->fresh()->status)->toBe('queued');
});

test('p2 item void after full refund of paid invoice keeps history immutable', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    qa4Settings();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($session);
    hardeningPay($branch, $invoice);
    qa4Refund($tenant, $branch, $invoice, $invoice->total_minor);
    expect($invoice->fresh()->status)->toBe('refunded')
        ->and($invoice->fresh()->paid_minor_cache)->toBe(0)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0);

    // Zero-net settled history: item void is now allowed (the
    // guest was made whole), financial rows stay untouched.
    $item = $order->items->first();
    $voided = app(OrderActions::class)->voidItem($item->fresh(), 'Refunded, not served');
    expect($voided->voided_at)->not->toBeNull()
        ->and($invoice->fresh()->status)->toBe('refunded')
        ->and($invoice->fresh()->allocations()->count())->toBe(1)
        ->and($invoice->fresh()->refunds()->count())->toBe(1);
});

test('p2 order payment cache refreshes on issuance void and reissue', function () {
    [$tenant, $branch, $biryani] = billingWorld();
    qa4Settings();
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'A', 'phone' => '01711111111']);
    $order = qa5OnlineOrder($branch, $biryani, customer: $customer);
    serveAllItems($order);
    $billing = app(BillingActions::class);

    // Full discount: zero-total paid at creation, cache follows
    // without waiting for a payment event.
    $free = $billing->issueForOrder($order, discountBp: 10000);
    expect($free->status)->toBe('paid')
        ->and($order->fresh()->payment_status_cache)->toBe('paid');

    $billing->voidInvoice($free, 'Wrong', hardeningManager($tenant, $branch));
    expect($order->fresh()->payment_status_cache)->toBe('unpaid');

    // Deliberate reprice (blank would copy the zero-total
    // historical snapshot exactly, by lineage design).
    $reissued = $billing->issueForOrder($order->fresh(), discountBp: 0);
    expect($reissued->balance_minor_cache)->toBeGreaterThan(0)
        ->and($order->fresh()->payment_status_cache)->toBe('unpaid');
    hardeningPay($branch, $reissued);
    expect($order->fresh()->payment_status_cache)->toBe('paid');
});

test('p2 loyalty earn is net-spend consistent across refund sequences', function () {
    [$tenant, $branch] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $item1000 = qa4Product($tenant, 'Thousand Taka Item', 100000);
    $billing = app(BillingActions::class);

    // Sequence 1: pay 400, refund 400, collect 600 → net 600.
    $customer1 = Customer::create(['tenant_id' => $tenant->id, 'name' => 'One', 'phone' => '01711111111']);
    $order1 = qa5OnlineOrder($branch, $item1000, customer: $customer1);
    $invoice1 = $billing->issueForOrder($order1);
    qa4PayAmount($branch, $invoice1, 40000);
    qa4Refund($tenant, $branch, $invoice1, 40000);
    qa4PayAmount($branch, $invoice1, 60000);
    expect($invoice1->fresh()->balance_minor_cache)->toBe(0);

    // Sequence 2: pay 1000, refund 400 → net 600.
    $customer2 = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Two', 'phone' => '01722222222']);
    $order2 = qa5OnlineOrder($branch, $item1000, customer: $customer2);
    $invoice2 = $billing->issueForOrder($order2);
    qa4PayAmount($branch, $invoice2, 100000);
    qa4Refund($tenant, $branch, $invoice2, 40000);

    $net1 = (int) LoyaltyTransaction::query()->where('customer_id', $customer1->id)->sum('points_delta');
    $net2 = (int) LoyaltyTransaction::query()->where('customer_id', $customer2->id)->sum('points_delta');
    // 1 point per ৳100 of net spend: both sequences net ৳600.
    expect($net1)->toBe(6)->and($net2)->toBe(6)
        ->and($customer1->fresh()->loyalty_points_cache)->toBe(6)
        ->and($customer2->fresh()->loyalty_points_cache)->toBe(6);
});

test('p2 unmatched historical complimentary line is retained exactly once', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    qa4Settings();
    $free = qaComplimentary($tenant, $branch);
    // P and complimentary C share the still-active order; Q is
    // the other order, grouped with C in the split.
    $orderP = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $free->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    $orderQ = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session->fresh());
    serveAllItems($orderP);
    $pItems = $orderP->items->keyBy('product_id');
    $qItem = $orderQ->items->first();
    $billing = app(BillingActions::class);
    $invoices = $billing->splitByItems($session, [
        [$pItems[$biryani->id]->id],
        [$qItem->id, $pItems[$free->id]->id],
    ], discountBp: 1000);
    $billing->voidInvoice($invoices[0], 'Wrong', hardeningManager($tenant, $branch));
    $billing->voidInvoice($invoices[1], 'Wrong', hardeningManager($tenant, $branch));
    app(OrderActions::class)->cancel($orderQ->fresh(), $orderQ->fresh()->version, 'Walkout');

    $issued = $billing->issueForSessionInvoices($session->fresh());
    $zeroLines = collect($issued)->flatMap(fn ($i) => $i->lines)->where('order_item_id', $pItems[$free->id]->id);
    expect($zeroLines)->toHaveCount(1);
});

test('p2 historical receipt footer null is preserved under settings change', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    qa4Settings();
    app(TenantSettings::class)->set('billing.receipt_footer', null);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($session, discountBp: 1000);
    expect($invoice->receipt_footer_snapshot)->toBeNull();
    $billing->voidInvoice($invoice, 'Wrong', hardeningManager($tenant, $branch));

    app(TenantSettings::class)->set('billing.receipt_footer', 'Thank you, come again');
    $reissued = $billing->issueForSession($session->fresh());
    expect($reissued->receipt_footer_snapshot)->toBeNull()
        ->and($reissued->total_minor)->toBe($invoice->total_minor);
});
