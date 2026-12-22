<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Customers\Models\Review;
use App\Modules\Customers\ReviewService;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\ScreenshotSeeder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * P2C-04: loyalty earn/redeem with void refunds, and verified
 * reviews (own completed orders only, once per order).
 */
function loyaltyWorld(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    $branch = Branch::where('slug', 'main')->firstOrFail();
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Loyal', 'phone' => '+8801712345678']);
    $kacchi = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name_en', 'Mutton Kacchi Biryani')->firstOrFail();

    return [$tenant, $branch, $customer, $kacchi];
}

function payInvoice($branch, $invoice): void
{
    app(BillingActions::class)->recordPayment($branch, 'cash', $invoice->balance_minor_cache, [$invoice->id => $invoice->balance_minor_cache], (string) Str::uuid(), null, $invoice->balance_minor_cache);
}

test('paying an invoice earns one point per 100 taka, once', function () {
    [$tenant, $branch, $customer, $kacchi] = loyaltyWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 3]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'Loyal', '+8801712345678', true, $customer);
    $invoice = app(BillingActions::class)->issueForOrder($order);

    payInvoice($branch, $invoice);
    $expected = intdiv($invoice->total_minor, 10000);
    expect(app(LoyaltyService::class)->balance($customer))->toBe($expected)
        ->and($expected)->toBeGreaterThan(0);

    // Earning is idempotent per invoice.
    app(LoyaltyService::class)->earnForPaidInvoice($invoice->fresh());
    expect(LoyaltyTransaction::query()->where('reason', 'earn')->count())->toBe(1);
});

test('redeeming 100 points discounts 50 taka and deducts the points', function () {
    [$tenant, $branch, $customer, $kacchi] = loyaltyWorld();
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'points_delta' => 250, 'reason' => 'earn']);

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 2]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'Loyal', '+8801712345678', true, $customer);
    $plain = app(BillingActions::class)->issueForOrder($order);
    $plainTotal = $plain->total_minor;

    $order2 = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 2]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'Loyal', '+8801712345678', true, $customer);
    $discounted = app(BillingActions::class)->issueForOrder($order2, null, null, null, 200);

    expect($discounted->loyalty_points_redeemed)->toBe(200)
        ->and($discounted->loyalty_discount_minor)->toBe(10000)
        ->and($discounted->total_minor)->toBeLessThan($plainTotal)
        ->and(app(LoyaltyService::class)->balance($customer))->toBe(50);
});

test('redemption beyond the balance is refused and nothing is written', function () {
    [$tenant, $branch, $customer, $kacchi] = loyaltyWorld();
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'points_delta' => 50, 'reason' => 'earn']);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'Loyal', '+8801712345678', true, $customer);

    expect(fn () => app(BillingActions::class)->issueForOrder($order, null, null, null, 100))
        ->toThrow(ValidationException::class);
    expect($order->invoices()->count())->toBe(0)
        ->and(app(LoyaltyService::class)->balance($customer))->toBe(50);
});

test('voiding an invoice returns redeemed points', function () {
    [$tenant, $branch, $customer, $kacchi] = loyaltyWorld();
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'points_delta' => 300, 'reason' => 'earn']);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'Loyal', '+8801712345678', true, $customer);
    $invoice = app(BillingActions::class)->issueForOrder($order, null, null, null, 100);
    expect(app(LoyaltyService::class)->balance($customer))->toBe(200);

    $actor = TenantMembership::query()->where('tenant_id', $tenant->id)->firstOrFail();
    app(BillingActions::class)->voidInvoice($invoice, 'test void', $actor);
    expect(app(LoyaltyService::class)->balance($customer))->toBe(300);
});

test('only the owner of a completed order can review it, once', function () {
    [$tenant, $branch, $customer, $kacchi] = loyaltyWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'Loyal', '+8801712345678', true, $customer);
    $reviews = app(ReviewService::class);

    // Not completed yet.
    expect(fn () => $reviews->review($customer, $order, 5, 'Great'))
        ->toThrow(ValidationException::class);

    $order->forceFill(['order_status' => 'completed', 'fulfilment_status' => 'completed'])->save();

    // Completed but unpaid: verified reviews require payment.
    expect(fn () => $reviews->review($customer, $order->fresh(), 5))
        ->toThrow(ValidationException::class);

    $invoice = app(BillingActions::class)->issueForOrder($order->fresh());
    payInvoice($branch, $invoice);

    // Another customer cannot review it.
    $other = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Other', 'phone' => '+8801812345678']);
    expect(fn () => $reviews->review($other, $order->fresh(), 5))
        ->toThrow(ValidationException::class);

    $review = $reviews->review($customer, $order->fresh(), 5, 'Excellent kacchi');
    expect($review->rating)->toBe(5)->and($review->is_visible)->toBeTrue();

    expect(fn () => $reviews->review($customer, $order->fresh(), 4))
        ->toThrow(ValidationException::class)
        ->and(fn () => $reviews->review($customer, $order->fresh(), 6))
        ->toThrow(ValidationException::class);
});

test('hidden reviews disappear from the public home page', function () {
    [$tenant, $branch, $customer, $kacchi] = loyaltyWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'Loyal', '+8801712345678', true, $customer);
    $order->forceFill(['order_status' => 'completed', 'fulfilment_status' => 'completed'])->save();
    $invoice = app(BillingActions::class)->issueForOrder($order->fresh());
    payInvoice($branch, $invoice);
    $review = app(ReviewService::class)->review($customer, $order->fresh(), 5, 'Best biryani in town');

    test()->get('/r/dhaka-darbar')->assertOk()->assertSee('Best biryani in town');

    $review->forceFill(['is_visible' => false])->save();
    test()->get('/r/dhaka-darbar')->assertOk()->assertDontSee('Best biryani in town');
});
