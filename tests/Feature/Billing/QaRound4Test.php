<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Customers\ReviewService;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\OrderActions;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Pos\Livewire\PosScreen;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * QA round 4 (2026-12-24): financial-correctness blockers on
 * PR #43 head e7a2daf — partial-collection refund visibility,
 * item-void bypass, historical lineage/split bypass, loyalty
 * attribution, aggregate order payment status, plus the
 * additional corrective cases from the verdict.
 */
function qa4Settings(): void
{
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'exclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
}

function qa4Product($tenant, string $name, int $priceMinor): Product
{
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);

    return Product::factory()->create([
        'tenant_id' => $tenant->id, 'category_id' => $category->id,
        'name_en' => $name, 'price_minor' => $priceMinor, 'station' => 'kitchen',
    ]);
}

function qa4Refund($tenant, $branch, Invoice $invoice, int $amountMinor): void
{
    $billing = app(BillingActions::class);
    $payment = $invoice->fresh()->allocations()->latest('id')->firstOrFail()->payment()->firstOrFail();
    $manager = hardeningManager($tenant, $branch);
    $refund = $billing->requestRefund($manager, $payment, $invoice->fresh(), $amountMinor, 'guest_complaint', (string) Str::uuid());
    $billing->approveRefund($refund, $manager);
    $billing->payRefund($manager, $refund);
}

function qa4PayAmount($branch, Invoice $invoice, int $amountMinor): void
{
    app(BillingActions::class)->recordPayment(
        $branch, 'cash', $amountMinor, [$invoice->id => $amountMinor],
        (string) Str::uuid(), null, $amountMinor,
    );
}

test('p1-1 partial collection fully refunded keeps collectible balance visible and collectable', function () {
    [$tenant, $branch, , , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    app(TenantContext::class)->setBranch($branch);
    $item100 = qa4Product($tenant, 'Hundred Taka Item', 10000);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $item100->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);

    $invoice = app(BillingActions::class)->issueForSession($session);
    expect($invoice->total_minor)->toBe(10000);
    qa4PayAmount($branch, $invoice, 4000);
    qa4Refund($tenant, $branch, $invoice, 4000);

    $fresh = $invoice->fresh();
    // ৳60 is still collectible: status must not claim the whole
    // bill was refunded, and balance/history drive visibility.
    expect($fresh->balance_minor_cache)->toBe(6000)
        ->and($fresh->paid_minor_cache)->toBe(0)
        ->and($fresh->status)->toBe('partially_refunded')
        ->and($session->fresh()->hasUnpaidInvoices())->toBeTrue();

    // Cancellation is blocked by the outstanding balance, not
    // waved through because the status says refunded.
    expect(fn () => app(OrderActions::class)->cancel($order->fresh(), $order->fresh()->version, 'Walkout'))
        ->toThrow(ValidationException::class);

    // The cashier still sees it in the table outstanding list.
    $table = $session->table()->firstOrFail();
    Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->assertSee('Outstanding on this table')
        ->assertSee('৳60.00');

    // Collect the remaining ৳60 and close.
    qa4PayAmount($branch, $invoice, 6000);
    expect($invoice->fresh()->balance_minor_cache)->toBe(0)
        ->and(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

test('p1-1 partial refund with positive balance stays in pos outstanding lists', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    qa4Settings();
    app(TenantContext::class)->setBranch($branch);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);
    $invoice = app(BillingActions::class)->issueForSession($session);
    qa4PayAmount($branch, $invoice, 20000);
    qa4Refund($tenant, $branch, $invoice, 5000);

    $fresh = $invoice->fresh();
    expect($fresh->status)->toBe('partially_refunded')
        ->and($fresh->balance_minor_cache)->toBe($fresh->total_minor - 20000)
        ->and($fresh->balance_minor_cache)->toBeGreaterThan(0);

    $table = $session->table()->firstOrFail();
    Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->assertSee('Outstanding on this table');
});

test('p1-2 voiding an invoiced unserved item is rejected, unbilled void still works', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    qa4Settings();
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    // Not served yet. Bill only via session invoice covering both.
    $invoice = app(BillingActions::class)->issueForSession($session);
    $billedItem = $order->items->first();

    expect(fn () => app(OrderActions::class)->voidItem($billedItem, 'Guest changed mind'))
        ->toThrow(ValidationException::class, 'invoice');
    expect($billedItem->fresh()->voided_at)->toBeNull()
        ->and($invoice->fresh()->status)->toBe('issued');

    // After voiding the invoice, the item void is allowed again.
    [$tenant] = [$session->tenant()->firstOrFail()];
    app(BillingActions::class)->voidInvoice($invoice, 'Wrong bill', hardeningManager($tenant, $branch));
    $voided = app(OrderActions::class)->voidItem($billedItem->fresh(), 'Guest changed mind');
    expect($voided->voided_at)->not->toBeNull();
});

test('p1-3 blank reissue after explicit zero override does not restore obsolete discount', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    qa4Settings();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);
    $billing = app(BillingActions::class);
    $manager = hardeningManager($tenant, $branch);

    $discounted = $billing->issueForSession($session, discountBp: 1000);
    expect($discounted->discount_minor)->toBeGreaterThan(0);
    $billing->voidInvoice($discounted, 'Reprice', $manager);

    // Explicit zero override: deliberate repricing, no discount.
    $zero = $billing->issueForSession($session->fresh(), discountBp: 0);
    expect($zero->discount_minor)->toBe(0);
    $billing->voidInvoice($zero, 'Reprice again', $manager);

    // Blank reissue must copy the LATEST applicable snapshot
    // (zero discount), never resurrect the obsolete discount.
    $reissued = $billing->issueForSession($session->fresh());
    expect($reissued->discount_minor)->toBe(0)
        ->and($reissued->total_minor)->toBe($zero->total_minor)
        ->and($reissued->total_minor)->not->toBe($discounted->total_minor);
});

test('p1-3 splits cannot bypass policy a historical partition', function () {
    [, $branch, , $kebab, $session] = qaMixedWorld();
    $second = app(PlaceOrder::class)->execute($branch, [['product_id' => $kebab->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh());
    serveAllItems($second);
    $billing = app(BillingActions::class);

    expect(fn () => $billing->splitEvenly($session->fresh(), 2))
        ->toThrow(ValidationException::class, 'historical');
    $items = $second->items->pluck('id')->all();
    $all = OrderItem::query()
        ->whereHas('order', fn ($q) => $q->where('table_session_id', $session->id))
        ->pluck('id')->all();
    expect(fn () => $billing->splitByItems($session->fresh(), [$items, array_values(array_diff($all, $items))]))
        ->toThrow(ValidationException::class, 'historical');

    // Normal billing preserves policy A exactly: ৳557.86.
    $issued = $billing->issueForSessionInvoices($session->fresh());
    expect(array_sum(array_map(fn ($i) => $i->total_minor, $issued)))->toBe(55786);
});

test('p1-4 loyalty attribution survives session membership change and refund reverses earner', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    qa4Settings();
    $customerA = Customer::create(['tenant_id' => $tenant->id, 'name' => 'A', 'phone' => '01711111111']);
    $customerB = Customer::create(['tenant_id' => $tenant->id, 'name' => 'B', 'phone' => '01722222222']);

    $orderA = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 4]], (string) Str::uuid(), $session, null, 'pos', 'dine_in', 'A', '01711111111', true, $customerA);
    serveAllItems($orderA);
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($session);
    expect($invoice->loyalty_customer_id)->toBe($customerA->id);
    hardeningPay($branch, $invoice);
    $earned = (int) LoyaltyTransaction::query()->where('invoice_id', $invoice->id)->where('reason', 'earn')->sum('points_delta');
    expect($earned)->toBeGreaterThan(0)
        ->and($customerA->fresh()->loyalty_points_cache)->toBe($earned);

    // Customer B joins the session; refund must still reverse A.
    $orderB = app(PlaceOrder::class)->execute($branch, [['product_id' => $kebab->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh(), null, 'pos', 'dine_in', 'B', '01722222222', true, $customerB);
    serveAllItems($orderB);
    qa4Refund($tenant, $branch, $invoice, $invoice->total_minor);

    expect($customerA->fresh()->loyalty_points_cache)->toBe(0)
        ->and((int) LoyaltyTransaction::query()->where('customer_id', $customerA->id)->sum('points_delta'))->toBe(0)
        ->and((int) LoyaltyTransaction::query()->where('customer_id', $customerB->id)->sum('points_delta'))->toBe(0);
});

test('p1-4 split and reissued invoices pin loyalty customer', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    qa4Settings();
    $customerA = Customer::create(['tenant_id' => $tenant->id, 'name' => 'A', 'phone' => '01711111111']);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 2]], (string) Str::uuid(), $session, null, 'pos', 'dine_in', 'A', '01711111111', true, $customerA);
    serveAllItems($order);
    $billing = app(BillingActions::class);
    $shares = $billing->splitEvenly($session, 2, discountBp: 1000);
    foreach ($shares as $share) {
        expect($share->fresh()->loyalty_customer_id)->toBe($customerA->id);
    }
    $billing->voidInvoice($shares[1], 'Guest left', hardeningManager($tenant, $branch));
    $reissued = $billing->issueForSession($session->fresh());
    expect($reissued->loyalty_customer_id)->toBe($customerA->id);
});

test('p1-5 order payment status aggregates across policy a invoices both orders', function () {
    [, $branch, , $kebab, $session] = qaMixedWorld();
    $second = app(PlaceOrder::class)->execute($branch, [['product_id' => $kebab->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh());
    serveAllItems($second);
    $billing = app(BillingActions::class);
    [$reissued, $new] = $billing->issueForSessionInvoices($session->fresh());
    $firstOrder = $session->orders()->orderBy('id')->firstOrFail();

    // Paying one invoice must not mark the whole order paid
    // while sibling coverage is outstanding.
    hardeningPay($branch, $new);
    expect($second->fresh()->payment_status_cache)->toBe('paid')
        ->and($firstOrder->fresh()->payment_status_cache)->not->toBe('paid');

    hardeningPay($branch, $reissued);
    expect($firstOrder->fresh()->payment_status_cache)->toBe('paid');
});

test('p1-5 mixed refund does not mark order refunded while sibling paid, review needs full settlement', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    qa4Settings();
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'A', 'phone' => '01711111111']);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 2]], (string) Str::uuid(), $session, null, 'pos', 'dine_in', 'A', '01711111111', true, $customer);
    serveAllItems($order);
    app(OrderActions::class)->complete($order->fresh(), $order->fresh()->version);
    $billing = app(BillingActions::class);
    $shares = $billing->splitEvenly($session, 2);
    // Split invoices are session-scoped; order status must
    // aggregate them through their lines.
    hardeningPay($branch, $shares[0]);
    expect($order->fresh()->payment_status_cache)->toBe('partially_paid');
    expect(fn () => app(ReviewService::class)->review($customer, $order->fresh(), 5, 'Great'))
        ->toThrow(ValidationException::class, 'paid');

    hardeningPay($branch, $shares[1]);
    expect($order->fresh()->payment_status_cache)->toBe('paid');
    qa4Refund($tenant, $branch, $shares[1], $shares[1]->total_minor);
    expect($order->fresh()->payment_status_cache)->toBe('partially_paid');
    $review = app(ReviewService::class)->review($customer, $order->fresh(), 5, 'Great');
    expect($review->rating)->toBe(5);
});

test('additional complimentary-only historic invoice is copied alongside positive invoice', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    qa4Settings();
    $free = qaComplimentary($tenant, $branch);
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $free->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    serveAllItems($order);
    $items = $order->items->keyBy('product_id');
    $billing = app(BillingActions::class);
    $invoices = $billing->splitByItems($session, [
        [$items[$biryani->id]->id],
        [$items[$free->id]->id],
    ], discountBp: 1000);
    $billing->voidInvoice($invoices[0], 'Wrong', hardeningManager($tenant, $branch));
    $billing->voidInvoice($invoices[1], 'Wrong', hardeningManager($tenant, $branch));

    $issued = $billing->issueForSessionInvoices($session->fresh());
    $zeroLines = collect($issued)->flatMap(fn ($i) => $i->lines)->where('order_item_id', $items[$free->id]->id);
    expect($zeroLines)->toHaveCount(1)
        ->and(array_sum(array_map(fn ($i) => $i->total_minor, $issued)))->toBe($invoices[0]->total_minor);
});

test('additional snapshot copy preserves vat and service metadata after settings change', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    qa4Settings();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($session, discountBp: 1000);
    $billing->voidInvoice($invoice, 'Wrong', hardeningManager($tenant, $branch));

    app(TenantSettings::class)->set('billing.vat_rate_bp', 1500);
    app(TenantSettings::class)->set('billing.vat_mode', 'inclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 1000);

    $reissued = $billing->issueForSession($session->fresh());
    expect($reissued->vat_rate_snapshot)->toBe(500)
        ->and($reissued->vat_mode_snapshot)->toBe('exclusive')
        ->and($reissued->service_charge_rate_snapshot)->toBe(500)
        ->and($reissued->total_minor)->toBe($invoice->total_minor);
});

test('additional zero-total paid invoice cancellation directs to void path', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    qa4Settings();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);
    $invoice = app(BillingActions::class)->issueForSession($session, discountBp: 10000);
    expect($invoice->total_minor)->toBe(0)->and($invoice->status)->toBe('paid');

    expect(fn () => app(OrderActions::class)->cancel($order->fresh(), $order->fresh()->version, 'Walkout'))
        ->toThrow(ValidationException::class, 'void');
});

test('additional blank discount resets on table switch, deliberate zero preserved in transaction', function () {
    [, $branch, , , $session] = billingWorld();
    app(TenantContext::class)->setBranch($branch);
    $table = $session->table()->firstOrFail();
    $other = DiningTable::create(['tenant_id' => $session->tenant_id, 'branch_id' => $branch->id, 'name' => 'T2']);

    $component = Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->set('discountPercent', '10')
        ->call('selectTable', $other->id)
        ->assertSet('discountPercent', '');

    $component->set('discountPercent', '0')
        ->assertSet('discountPercent', '0');
});

test('additional unmatched historical fallback does not silently discard discount', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    qa4Settings();
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($session, discountBp: 1000);
    $billing->voidInvoice($invoice, 'Wrong', hardeningManager($tenant, $branch));
    // Void one item after invoice void: residual no longer
    // matches the historical snapshot exactly.
    $item = $order->items->first();
    app(OrderActions::class)->voidItem($item->fresh(), 'Not served');

    // Blank billing must surface repricing, not silently drop
    // the historical discount.
    expect(fn () => $billing->issueForSession($session->fresh()))
        ->toThrow(ValidationException::class, 'discount');

    // Deliberate explicit zero reprices visibly.
    $repriced = $billing->issueForSession($session->fresh(), discountBp: 0);
    expect($repriced->discount_minor)->toBe(0);
});

test('additional pos item selection exposes partially covered residual', function () {
    [, $branch, , , $session] = qaMixedWorld();
    app(TenantContext::class)->setBranch($branch);
    $table = $session->table()->firstOrFail();
    // Remaining residual is half the biryani (14000 of 28000).
    Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->assertSee('140.00');
});

test('additional policy a takeaway checkout keeps sibling context when branch list crowded', function () {
    [$tenant, $branch, $biryani, $kebab] = billingWorld();
    qa4Settings();
    app(TenantContext::class)->setBranch($branch);
    $billing = app(BillingActions::class);

    // Crowd the branch-wide open list beyond its cap of 10.
    for ($i = 0; $i < 11; $i++) {
        $other = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'pos', 'takeaway');
        $billing->issueForOrder($other);
    }

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'pos', 'takeaway');
    serveAllItems($order);
    $discounted = $billing->issueForOrder($order, discountBp: 1000);
    $billing->voidInvoice($discounted, 'Add item', hardeningManager($tenant, $branch));
    OrderItem::create([
        'tenant_id' => $tenant->id, 'order_id' => $order->id, 'product_id' => $kebab->id,
        'name_snapshot_en' => $kebab->name_en, 'name_snapshot_bn' => $kebab->name_bn ?? $kebab->name_en,
        'unit_price_minor_snapshot' => 38000, 'qty' => 1, 'line_total_minor' => 38000,
        'fulfilment_status' => 'served', 'station' => 'kitchen', 'served_at' => now(),
    ]);

    $issued = $billing->issueForOrderInvoices($order->fresh());
    expect($issued)->toHaveCount(2)
        ->and($issued[0]->total_minor)->toBe(27783)
        ->and($issued[1]->total_minor)->toBe(41895)
        ->and($issued[0]->order_id)->toBe($order->id)
        ->and($issued[1]->order_id)->toBe($order->id);

    // Pay new-items invoice first: context must switch to the
    // sibling, not clear.
    $component = Livewire::test(PosScreen::class)
        ->call('selectInvoice', $issued[1]->id)
        ->call('pay')
        ->assertSee('Another invoice for this order is still open')
        ->assertSet('invoiceId', $issued[0]->id)
        ->assertSet('lastOrderId', $order->id);

    $component->call('pay')->assertSee('Paid.')->assertSet('invoiceId', null);
    expect($order->fresh()->payment_status_cache)->toBe('paid');
});
