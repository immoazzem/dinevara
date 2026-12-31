<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Customers\Filament\Resources\ReviewResource\Pages\EditReview;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Customers\Models\Review;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Filament\Resources\DeliveryZoneResource\Pages\CreateDeliveryZone;
use App\Modules\Ordering\Filament\Resources\DeliveryZoneResource\Pages\EditDeliveryZone;
use App\Modules\Ordering\Models\DeliveryZone;
use App\Modules\Ordering\Models\Order;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Platform\ReportsService;
use App\Modules\Pos\Livewire\PosScreen;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use Carbon\Carbon;
use Database\Seeders\ScreenshotSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * Phase 2C final focused pass regressions (independent review
 * round 2): split-bill quantity reporting, refund business
 * dates, POS loyalty customer isolation, and delivery-zone
 * branch enforcement through the actual Filament forms.
 */
function fpWorld(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    $branch = Branch::where('slug', 'main')->firstOrFail();
    app(TenantContext::class)->setBranch($branch);
    app(TenantContext::class)->setMembership(
        TenantMembership::withoutTenantScope()->where('tenant_id', $tenant->id)->where('role', 'owner')->firstOrFail()
    );

    return [$tenant, $branch];
}

function fpProduct(Tenant $tenant, string $name, int $priceMinor): Product
{
    // Own category: seeded categories carry modifier groups,
    // which would open the POS picker instead of adding to cart.
    $category = Category::withoutTenantScope()->create([
        'tenant_id' => $tenant->id,
        'name_en' => 'FP Category '.Str::random(4),
        'name_bn' => 'FP Category',
        'slug' => 'fp-category-'.Str::lower(Str::random(8)),
    ]);

    return Product::withoutTenantScope()->create([
        'tenant_id' => $tenant->id,
        'category_id' => $category->id,
        'name_en' => $name,
        'name_bn' => $name,
        'price_minor' => $priceMinor,
        'station' => 'kitchen',
    ]);
}

function fpSession(Branch $branch): array
{
    $table = DiningTable::create([
        'tenant_id' => $branch->tenant_id,
        'branch_id' => $branch->id,
        'name' => 'FP'.Str::random(4),
    ]);
    $session = app(TableSessionActions::class)->open($table, 3, null);

    return [$table, $session];
}

function fpPay(Branch $branch, Invoice $invoice): void
{
    app(BillingActions::class)->recordPayment($branch, 'cash', $invoice->balance_minor_cache, [$invoice->id => $invoice->balance_minor_cache], (string) Str::uuid(), null, $invoice->balance_minor_cache);
}

function fpRefund(Branch $branch, Invoice $invoice, int $amount, ?Carbon $paidAtUtc = null): void
{
    $payment = $invoice->allocations()->firstOrFail()->payment()->firstOrFail();
    $approver = TenantMembership::query()->where('tenant_id', $branch->tenant_id)->whereIn('role', ['owner', 'manager'])->firstOrFail();
    $refund = app(BillingActions::class)->requestRefund($approver, $payment, $invoice, $amount, 'final_pass_test', (string) Str::uuid());
    app(BillingActions::class)->approveRefund($refund, $approver);
    app(BillingActions::class)->payRefund($approver, $refund);
    if ($paidAtUtc !== null) {
        DB::table('refunds')->where('id', $refund->id)->update(['paid_at' => $paidAtUtc->format('Y-m-d H:i:s')]);
    }
}

function fpItemRow(Branch $branch, Product $product): ?object
{
    $today = Carbon::parse(BusinessDate::forBranch($branch));

    return app(ReportsService::class)->itemSales($branch, $today, $today)
        ->firstWhere('product_id', $product->id);
}

// ---- 1. Split-bill reporting accuracy ----

test('even split counts physical quantity once while revenue sums shares', function () {
    [$tenant, $branch] = fpWorld();
    $biryani = fpProduct($tenant, 'FP Split Biryani', 30000);
    [, $session] = fpSession($branch);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 2]], (string) Str::uuid(), $session);
    $invoices = app(BillingActions::class)->splitEvenly($session, 3);

    // Two biryanis split three ways must report as 2 sold, ৳600.
    $row = fpItemRow($branch, $biryani);
    expect($row)->not->toBeNull()
        ->and($row->qty)->toBe(2)
        ->and($row->revenue)->toBe(60000)
        ->and(collect($invoices)->sum('subtotal_minor'))->toBe(60000);

    $today = Carbon::parse(BusinessDate::forBranch($branch));
    $category = app(ReportsService::class)->categorySales($branch, $today, $today)
        ->first(fn ($r) => $r->qty >= 2 && $r->revenue >= 60000);
    expect($category)->not->toBeNull();
});

test('item split counts each item once with its own revenue', function () {
    [$tenant, $branch] = fpWorld();
    $a = fpProduct($tenant, 'FP Item A', 30000);
    $b = fpProduct($tenant, 'FP Item B', 20000);
    [, $session] = fpSession($branch);

    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $a->id, 'qty' => 2],
        ['product_id' => $b->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    [$itemA, $itemB] = $order->items->pluck('id')->all();
    app(BillingActions::class)->splitByItems($session, [[$itemA], [$itemB]]);

    expect(fpItemRow($branch, $a)->qty)->toBe(2)
        ->and(fpItemRow($branch, $a)->revenue)->toBe(60000)
        ->and(fpItemRow($branch, $b)->qty)->toBe(1)
        ->and(fpItemRow($branch, $b)->revenue)->toBe(20000);
});

test('even split with discount reports discounted revenue and single quantity', function () {
    [$tenant, $branch] = fpWorld();
    $dish = fpProduct($tenant, 'FP Discount Dish', 30000);
    [, $session] = fpSession($branch);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $dish->id, 'qty' => 2]], (string) Str::uuid(), $session);
    app(BillingActions::class)->splitEvenly($session, 3, discountBp: 1000);

    $row = fpItemRow($branch, $dish);
    expect($row->qty)->toBe(2)
        ->and($row->revenue)->toBe(54000);
});

test('partial refund on one split share nets revenue but keeps quantity', function () {
    [$tenant, $branch] = fpWorld();
    $dish = fpProduct($tenant, 'FP Partial Refund Dish', 30000);
    [, $session] = fpSession($branch);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $dish->id, 'qty' => 2]], (string) Str::uuid(), $session);
    $invoices = app(BillingActions::class)->splitEvenly($session, 3);
    fpPay($branch, $invoices[0]);
    fpRefund($branch, $invoices[0], 10000);

    // Independent expectation: food revenue = 60000 minus the
    // refund's food share on share 1 (refund × food net / total).
    $share = $invoices[0]->fresh();
    $foodNet = (int) $share->subtotal_minor - (int) $share->discount_minor;
    $foodShare = intdiv(10000 * $foodNet, (int) $share->total_minor);

    $row = fpItemRow($branch, $dish);
    expect($row->qty)->toBe(2)
        ->and($row->revenue)->toBe(60000 - $foodShare);
});

test('full refunds of every split share net item revenue to zero', function () {
    [$tenant, $branch] = fpWorld();
    $dish = fpProduct($tenant, 'FP Full Refund Dish', 30000);
    [, $session] = fpSession($branch);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $dish->id, 'qty' => 2]], (string) Str::uuid(), $session);
    $invoices = app(BillingActions::class)->splitEvenly($session, 3);
    foreach ($invoices as $invoice) {
        fpPay($branch, $invoice);
        fpRefund($branch, $invoice, (int) $invoice->total_minor);
    }

    $row = fpItemRow($branch, $dish);
    expect($row->qty)->toBe(2)
        ->and($row->revenue)->toBe(0);
});

test('voiding split shares removes their revenue and quantity follows non-voided lines', function () {
    [$tenant, $branch] = fpWorld();
    $dish = fpProduct($tenant, 'FP Void Dish', 30000);
    [, $session] = fpSession($branch);
    $manager = TenantMembership::query()->where('tenant_id', $tenant->id)->whereIn('role', ['owner', 'manager'])->firstOrFail();

    app(PlaceOrder::class)->execute($branch, [['product_id' => $dish->id, 'qty' => 2]], (string) Str::uuid(), $session);
    $invoices = app(BillingActions::class)->splitEvenly($session, 3);

    app(BillingActions::class)->voidInvoice($invoices[1], 'guest_left', $manager);
    $row = fpItemRow($branch, $dish);
    $remainingFood = (int) $invoices[0]->subtotal_minor + (int) $invoices[2]->subtotal_minor;
    expect($row->qty)->toBe(2)
        ->and($row->revenue)->toBe($remainingFood);

    app(BillingActions::class)->voidInvoice($invoices[0], 'guest_left', $manager);
    app(BillingActions::class)->voidInvoice($invoices[2], 'guest_left', $manager);
    expect(fpItemRow($branch, $dish))->toBeNull();
});

// ---- 2. Refund business dates ----

test('refunds group by branch business date around midnight and the 04:00 cutoff', function () {
    [$tenant, $branch] = fpWorld();
    $dish = fpProduct($tenant, 'FP Refund Date Dish', 30000);
    [, $session] = fpSession($branch);
    $today = BusinessDate::forBranch($branch);
    $tz = $branch->timezone ?: 'Asia/Dhaka';

    app(PlaceOrder::class)->execute($branch, [['product_id' => $dish->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);
    fpPay($branch, $invoice);

    // Paid 02:30 local on the next calendar day: before the
    // 04:00 cutoff, so it belongs to today's business date.
    $paidAt = Carbon::parse($today, $tz)->addDay()->setTime(2, 30)->utc();
    fpRefund($branch, $invoice, 5000, $paidAt);

    $reports = app(ReportsService::class);
    $todayRow = $reports->financial($branch, Carbon::parse($today), Carbon::parse($today))->first();
    $tomorrow = Carbon::parse($today)->addDay();
    $tomorrowRow = $reports->financial($branch, $tomorrow, $tomorrow)->first();

    expect($todayRow->refunded)->toBeGreaterThanOrEqual(5000)
        ->and((int) ($tomorrowRow->refunded ?? 0))->toBe(0)
        ->and($reports->dashboard($branch, Carbon::parse($today))['refunded_minor'])->toBeGreaterThanOrEqual(5000);
});

test('refund paid after the cutoff lands on the next business date and attributions reconcile', function () {
    [$tenant, $branch] = fpWorld();
    $dish = fpProduct($tenant, 'FP Reconcile Dish', 30000);
    [, $session] = fpSession($branch);
    $today = BusinessDate::forBranch($branch);
    $tz = $branch->timezone ?: 'Asia/Dhaka';

    app(PlaceOrder::class)->execute($branch, [['product_id' => $dish->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);
    fpPay($branch, $invoice);

    // 04:30 local next day: after cutoff → next business date.
    $paidAt = Carbon::parse($today, $tz)->addDay()->setTime(4, 30)->utc();
    fpRefund($branch, $invoice, 5000, $paidAt);

    $reports = app(ReportsService::class);
    $tomorrow = Carbon::parse($today)->addDay();
    $tomorrowRow = $reports->financial($branch, $tomorrow, $tomorrow)->first();
    expect($tomorrowRow->refunded)->toBe(5000);

    // Sale-date attribution: today's item revenue is already
    // net of the refund even though refund-date reporting puts
    // the refund tomorrow. Over both dates the money reconciles.
    $foodNet = (int) $invoice->subtotal_minor - (int) $invoice->discount_minor;
    $foodShare = intdiv(5000 * $foodNet, (int) $invoice->total_minor);
    expect(fpItemRow($branch, $dish)->revenue)->toBe($foodNet - $foodShare);

    $range = $reports->financial($branch, Carbon::parse($today), $tomorrow);
    expect((int) $range->sum('refunded'))->toBeGreaterThanOrEqual(5000);
});

// ---- 3. POS loyalty customer isolation ----

test('POS clears customer loyalty state on table and mode changes', function () {
    [$tenant, $branch] = fpWorld();
    [$tableA] = fpSession($branch);
    [$tableB] = fpSession($branch);

    $component = Livewire::test(PosScreen::class)
        ->call('selectTable', $tableA->id)
        ->set('customerPhone', '01712345678')
        ->set('loyaltyPoints', '200')
        ->call('selectTable', $tableB->id)
        ->assertSet('customerPhone', '')
        ->assertSet('loyaltyPoints', '');

    $component->set('customerPhone', '01712345678')
        ->set('loyaltyPoints', '200')
        ->call('setMode', 'takeaway')
        ->assertSet('customerPhone', '')
        ->assertSet('loyaltyPoints', '');
});

test('consecutive POS customers never inherit the previous phone or points', function () {
    [$tenant, $branch] = fpWorld();
    $dish = fpProduct($tenant, 'FP POS Dish', 30000);
    $customerA = Customer::create(['tenant_id' => $tenant->id, 'name' => 'A', 'phone' => '+8801711111111', 'status' => 'active']);
    $customerB = Customer::create(['tenant_id' => $tenant->id, 'name' => 'B', 'phone' => '+8801722222222', 'status' => 'active']);
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customerA->id, 'points_delta' => 300, 'reason' => 'earn']);
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customerB->id, 'points_delta' => 300, 'reason' => 'earn']);
    [$tableA] = fpSession($branch);
    [$tableB] = fpSession($branch);

    // Customer A at table A redeems 100 points.
    Livewire::test(PosScreen::class)
        ->call('selectTable', $tableA->id)
        ->call('addProduct', $dish->id)
        ->call('placeOrder')
        ->set('customerPhone', '01711111111')
        ->set('loyaltyPoints', '100')
        ->call('bill')
        ->assertSet('customerPhone', '')
        ->assertSet('loyaltyPoints', '');

    $invoiceA = Invoice::query()->where('loyalty_customer_id', $customerA->id)->firstOrFail();
    expect(app(LoyaltyService::class)->balance($customerA))->toBe(200)
        ->and(app(LoyaltyService::class)->balance($customerB))->toBe(300);

    // Table B: fresh component state has no phone; entering
    // points without a phone must not redeem from A or B.
    Livewire::test(PosScreen::class)
        ->call('selectTable', $tableB->id)
        ->call('addProduct', $dish->id)
        ->call('placeOrder')
        ->set('loyaltyPoints', '100')
        ->call('bill');

    expect(app(LoyaltyService::class)->balance($customerA))->toBe(200)
        ->and(app(LoyaltyService::class)->balance($customerB))->toBe(300)
        ->and(Invoice::query()->where('loyalty_customer_id', $customerB->id)->exists())->toBeFalse();
});

test('shared-table POS redemption charges only the entered customer', function () {
    [$tenant, $branch] = fpWorld();
    $dish = fpProduct($tenant, 'FP Shared Dish', 30000);
    $customerA = Customer::create(['tenant_id' => $tenant->id, 'name' => 'A', 'phone' => '+8801733333333', 'status' => 'active']);
    $customerB = Customer::create(['tenant_id' => $tenant->id, 'name' => 'B', 'phone' => '+8801744444444', 'status' => 'active']);
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customerA->id, 'points_delta' => 300, 'reason' => 'earn']);
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customerB->id, 'points_delta' => 300, 'reason' => 'earn']);
    [$table, $session] = fpSession($branch);

    // Two guests share the table; each order names its customer.
    app(PlaceOrder::class)->execute($branch, [['product_id' => $dish->id, 'qty' => 1]], (string) Str::uuid(), $session, customer: $customerA);
    app(PlaceOrder::class)->execute($branch, [['product_id' => $dish->id, 'qty' => 1]], (string) Str::uuid(), $session, customer: $customerB);

    Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->set('customerPhone', '01744444444')
        ->set('loyaltyPoints', '100')
        ->call('bill');

    expect(app(LoyaltyService::class)->balance($customerB))->toBe(200)
        ->and(app(LoyaltyService::class)->balance($customerA))->toBe(300);
});

// ---- 4. Delivery-zone branch enforcement through Filament ----

function fpFilamentManager(Tenant $tenant, ?Branch $assignedBranch): User
{
    $user = User::create([
        'name' => 'FP Manager '.Str::random(4),
        'email' => 'fp-manager-'.Str::random(6).'@test.local',
        'password' => 'password',
    ]);
    $membership = TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'branch_id' => $assignedBranch?->id,
        'role' => 'manager',
        'status' => 'active',
    ]);
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($tenant);
    $context = app(TenantContext::class);
    $context->set($tenant);
    $context->setMembership($membership);

    return $user;
}

test('branch-assigned manager cannot create a zone for another branch through the form', function () {
    [$tenant, $branch] = fpWorld();
    $otherBranch = Branch::where('slug', 'banani')->firstOrFail();
    fpFilamentManager($tenant, $branch);

    Livewire::test(CreateDeliveryZone::class)
        ->fillForm([
            'branch_id' => $otherBranch->id,
            'name_en' => 'FP Forbidden Zone',
            'fee_minor' => 6000,
            'min_order_minor' => 20000,
        ])
        ->call('create')
        ->assertHasFormErrors(['branch_id']);

    expect(DeliveryZone::withoutTenantScope()->where('name_en', 'FP Forbidden Zone')->exists())->toBeFalse();

    Livewire::test(CreateDeliveryZone::class)
        ->fillForm([
            'branch_id' => $branch->id,
            'name_en' => 'FP Allowed Zone',
            'fee_minor' => 6000,
            'min_order_minor' => 20000,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(DeliveryZone::withoutTenantScope()->where('name_en', 'FP Allowed Zone')->where('branch_id', $branch->id)->exists())->toBeTrue();
});

test('branch-assigned manager cannot move a zone to another branch on edit', function () {
    [$tenant, $branch] = fpWorld();
    $otherBranch = Branch::where('slug', 'banani')->firstOrFail();
    $zone = DeliveryZone::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'name_en' => 'FP Edit Zone',
        'fee_minor' => 5000,
        'min_order_minor' => 10000,
        'is_active' => true,
    ]);
    fpFilamentManager($tenant, $branch);

    Livewire::test(EditDeliveryZone::class, ['record' => $zone->id])
        ->fillForm(['branch_id' => $otherBranch->id])
        ->call('save')
        ->assertHasFormErrors(['branch_id']);

    expect($zone->fresh()->branch_id)->toBe($branch->id);
});

test('cross-tenant manager cannot reach another tenant delivery zone edit page', function () {
    [$tenant, $branch] = fpWorld();
    $zone = DeliveryZone::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'name_en' => 'FP Cross Tenant Zone',
        'fee_minor' => 5000,
        'min_order_minor' => 10000,
        'is_active' => true,
    ]);
    $otherTenant = Tenant::where('slug', 'chawkbazar-kitchen')->firstOrFail();
    fpFilamentManager($otherTenant, null);

    test()->get("/admin/{$otherTenant->slug}/delivery-zones/{$zone->id}/edit")
        ->assertNotFound();
});

test('review moderation respects branch assignment and role through Filament', function () {
    [$tenant, $branch] = fpWorld();
    $otherBranch = Branch::where('slug', 'banani')->firstOrFail();
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Reviewer', 'phone' => '+8801755555555', 'status' => 'active']);
    [, $session] = fpSession($branch);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => fpProduct($tenant, 'FP Review Dish', 30000)->id, 'qty' => 1]], (string) Str::uuid(), $session, customer: $customer);

    $ownReview = Review::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'order_id' => $order->id,
        'customer_id' => $customer->id, 'rating' => 5, 'body' => 'Great', 'is_visible' => true,
    ]);
    $otherOrder = app(PlaceOrder::class)->execute($otherBranch, [['product_id' => fpProduct($tenant, 'FP Review Dish 2', 30000)->id, 'qty' => 1]], (string) Str::uuid(), customer: $customer);
    $otherReview = Review::create([
        'tenant_id' => $tenant->id, 'branch_id' => $otherBranch->id, 'order_id' => $otherOrder->id,
        'customer_id' => $customer->id, 'rating' => 1, 'body' => 'Bad', 'is_visible' => true,
    ]);

    fpFilamentManager($tenant, $branch);

    // Own branch: moderation works.
    Livewire::test(EditReview::class, ['record' => $ownReview->id])
        ->fillForm(['is_visible' => false])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($ownReview->fresh()->is_visible)->toBeFalse();

    // Other branch: the record is outside the scoped query.
    test()->get("/admin/{$tenant->slug}/reviews/{$otherReview->id}/edit")->assertNotFound();
    expect($otherReview->fresh()->is_visible)->toBeTrue();

    // Cashier has no reviews.moderate: the resource is closed
    // to them (Filament redirects away from the list page).
    $cashier = User::where('email', 'cashier@dhaka-darbar.test')->firstOrFail();
    $cashierMembership = TenantMembership::withoutTenantScope()
        ->where('tenant_id', $tenant->id)->where('user_id', $cashier->id)->firstOrFail();
    app(TenantContext::class)->setMembership($cashierMembership);
    expect($cashier->can('viewAny', Review::class))->toBeFalse();
    test()->actingAs($cashier)->get("/admin/{$tenant->slug}/reviews")->assertRedirect();
});
