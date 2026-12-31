<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Customers\Livewire\CustomerAuth;
use App\Modules\Customers\LogOtpSender;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Customers\Models\Review;
use App\Modules\Customers\OtpSender;
use App\Modules\Customers\OtpService;
use App\Modules\Customers\Policies\ReviewPolicy;
use App\Modules\Customers\ReviewService;
use App\Modules\Customers\UnconfiguredOtpSender;
use App\Modules\Floor\Actions\ReservationActions;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\Reservation;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\OnlineCheckout;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Livewire\OnlineOrdersBoard;
use App\Modules\Ordering\Models\DeliveryZone;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Policies\DeliveryZonePolicy;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Platform\ReportsService;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use App\Support\BusinessDate;
use Carbon\Carbon;
use Database\Seeders\ScreenshotSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 2C corrective pass regressions: atomic checkout, loyalty
 * financial integrity, reservation concurrency, atomic OTP,
 * authorization, order lifecycle, reporting reconciliation and
 * customer-facing financial transparency.
 */
function correctiveWorld(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    $branch = Branch::where('slug', 'main')->firstOrFail();
    $kacchi = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name_en', 'Mutton Kacchi Biryani')->firstOrFail();
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Corrective', 'phone' => '+8801712345678', 'status' => 'active']);

    return [$tenant, $branch, $kacchi, $customer];
}

function correctiveProduct(Tenant $tenant, int $priceMinor, string $name): Product
{
    $category = Category::withoutTenantScope()->where('tenant_id', $tenant->id)->firstOrFail();

    return Product::withoutTenantScope()->create([
        'tenant_id' => $tenant->id,
        'category_id' => $category->id,
        'name_en' => $name,
        'name_bn' => $name,
        'price_minor' => $priceMinor,
        'station' => 'kitchen',
    ]);
}

function correctivePay(Branch $branch, Invoice $invoice): void
{
    app(BillingActions::class)->recordPayment($branch, 'cash', $invoice->balance_minor_cache, [$invoice->id => $invoice->balance_minor_cache], (string) Str::uuid(), null, $invoice->balance_minor_cache);
}

/**
 * Forked-concurrency runner (same pattern as ConcurrencyTest):
 * children get fresh connections and hard-exit; results return
 * through files. Committed data must be cleaned by the caller.
 */
function runConcurrently2c(int $count, callable $work): array
{
    DB::commit();
    DB::disconnect();

    $dir = sys_get_temp_dir().'/dinevara-2c-concurrency-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $pids = [];

    for ($i = 0; $i < $count; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                DB::purge();
                DB::reconnect();
                $result = $work($i);
            } catch (Throwable $e) {
                $result = 'error:'.get_class($e).':'.$e->getMessage();
            }
            file_put_contents("{$dir}/{$i}.txt", $result);
            posix_kill(posix_getpid(), SIGKILL);
        }
        $pids[] = $pid;
    }

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    DB::reconnect();
    DB::beginTransaction();

    $results = [];
    for ($i = 0; $i < $count; $i++) {
        $results[] = (string) @file_get_contents("{$dir}/{$i}.txt");
        @unlink("{$dir}/{$i}.txt");
    }
    @rmdir($dir);

    return $results;
}

function correctiveRefund(Branch $branch, Invoice $invoice, int $amount): void
{
    $payment = $invoice->allocations()->firstOrFail()->payment()->firstOrFail();
    $approver = TenantMembership::query()->where('tenant_id', $branch->tenant_id)->whereIn('role', ['owner', 'manager'])->firstOrFail();
    $refund = app(BillingActions::class)->requestRefund($approver, $payment, $invoice, $amount, 'corrective_test', (string) Str::uuid());
    app(BillingActions::class)->approveRefund($refund, $approver);
    app(BillingActions::class)->payRefund($approver, $refund);
}

// ---- 1. Atomic online checkout ----

test('atomic checkout rolls back the order when invoice issuance fails', function () {
    [$tenant, $branch, $kacchi, $customer] = correctiveWorld();
    // Customer has 50 points; requesting 100 must fail inside the
    // checkout transaction and leave nothing behind.
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'points_delta' => 50, 'reason' => 'earn']);

    $uuid = (string) Str::uuid();
    expect(fn () => app(OnlineCheckout::class)->execute(
        $branch, [['product_id' => $kacchi->id, 'qty' => 1]], $uuid, 'takeaway',
        'Corrective', '+8801712345678', $customer, null, null, null, 100,
    ))->toThrow(ValidationException::class);

    expect(Order::query()->where('idempotency_key', $uuid)->exists())->toBeFalse()
        ->and(Invoice::query()->where('loyalty_customer_id', $customer->id)->exists())->toBeFalse()
        ->and(app(LoyaltyService::class)->balance($customer))->toBe(50);
});

test('duplicate checkout submission returns one order and one invoice', function () {
    [$tenant, $branch, $kacchi, $customer] = correctiveWorld();
    $uuid = (string) Str::uuid();
    $args = [$branch, [['product_id' => $kacchi->id, 'qty' => 1]], $uuid, 'takeaway', 'Corrective', '+8801712345678', $customer, null, null, 'less spicy', 0];

    $first = app(OnlineCheckout::class)->execute(...$args);
    $second = app(OnlineCheckout::class)->execute(...$args);

    expect($second->id)->toBe($first->id)
        ->and($first->invoices()->count())->toBe(1)
        ->and($first->fresh()->notes)->toBe('less spicy')
        ->and($first->kitchenTickets()->count())->toBeGreaterThan(0);
});

// ---- 2. Loyalty financial integrity ----

test('redemption spends only blocks the bill can absorb and preserves the rest', function () {
    [$tenant, $branch, $kacchi, $customer] = correctiveWorld();
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'points_delta' => 1000, 'reason' => 'earn']);

    // ৳30 bill: one block is worth ৳50, so nothing can be spent.
    $small = correctiveProduct($tenant, 3000, 'Small Item');
    $o1 = app(PlaceOrder::class)->execute($branch, [['product_id' => $small->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'C', '+8801712345678', true, $customer);
    $i1 = app(BillingActions::class)->issueForOrder($o1, null, null, null, 1000);
    expect($i1->loyalty_points_redeemed)->toBe(0)
        ->and($i1->loyalty_discount_minor)->toBe(0)
        ->and(app(LoyaltyService::class)->balance($customer))->toBe(1000);

    // ৳120 bill: exactly two blocks (৳100) are absorbed.
    $mid = correctiveProduct($tenant, 12000, 'Mid Item');
    $o2 = app(PlaceOrder::class)->execute($branch, [['product_id' => $mid->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'C', '+8801712345678', true, $customer);
    $i2 = app(BillingActions::class)->issueForOrder($o2, null, null, null, 1000);
    expect($i2->loyalty_points_redeemed)->toBe(200)
        ->and($i2->loyalty_discount_minor)->toBe(10000)
        ->and(app(LoyaltyService::class)->balance($customer))->toBe(800);
});

test('percentage discount and loyalty combine without overspending points', function () {
    [$tenant, $branch, $kacchi, $customer] = correctiveWorld();
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'points_delta' => 500, 'reason' => 'earn']);

    $item = correctiveProduct($tenant, 20000, 'Combo Item');
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $item->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'C', '+8801712345678', true, $customer);
    // 50% off leaves ৳100 room; loyalty may spend 2 blocks.
    $invoice = app(BillingActions::class)->issueForOrder($order, 5000, null, null, 500);

    expect($invoice->discount_minor)->toBe(20000)
        ->and($invoice->loyalty_discount_minor)->toBe(10000)
        ->and($invoice->loyalty_points_redeemed)->toBe(200)
        ->and(app(LoyaltyService::class)->balance($customer))->toBe(300);
});

test('shared table loyalty needs an explicit customer and credits only them', function () {
    [$tenant, $branch, $kacchi, $customer] = correctiveWorld();
    $other = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Other Guest', 'phone' => '+8801812345678', 'status' => 'active']);
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'points_delta' => 300, 'reason' => 'earn']);
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $other->id, 'points_delta' => 300, 'reason' => 'earn']);

    // Dedicated table, never an unordered pick from the seeded
    // floor: ScreenshotSeeder leaves T3/T5 with active sessions,
    // and PostgreSQL gives no row order without ORDER BY, so in
    // a full suite (heap churn from earlier committed/deleted
    // concurrency rows) firstOrFail() intermittently returned
    // occupied T3 and open() threw "already has an active
    // session". A table this test owns cannot be occupied.
    $table = DiningTable::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'name' => 'SHARED-'.Str::upper(Str::random(6)), 'zone' => 'main', 'seats' => 4, 'status_cache' => 'free',
    ]);
    $session = app(TableSessionActions::class)->open($table, 2, null, 'pos');
    app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), $session, null, 'qr', 'dine_in', 'A', '+8801712345678', true, $customer);
    app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), $session, null, 'qr', 'dine_in', 'B', '+8801812345678', true, $other);

    // No explicit redeemer on a shared table: refused.
    expect(fn () => app(BillingActions::class)->issueForSession($session->fresh(), null, null, null, 100))
        ->toThrow(ValidationException::class);

    $invoice = app(BillingActions::class)->issueForSession($session->fresh(), null, null, null, 100, $other);
    expect($invoice->loyalty_customer_id)->toBe($other->id)
        ->and(app(LoyaltyService::class)->balance($other))->toBe(200)
        ->and(app(LoyaltyService::class)->balance($customer))->toBe(300);

    correctivePay($branch, $invoice);
    $earned = intdiv($invoice->total_minor, 10000);
    expect(app(LoyaltyService::class)->balance($other))->toBe(200 + $earned)
        ->and(app(LoyaltyService::class)->balance($customer))->toBe(300);
});

test('full refund reverses earn and restores redeemed points; partial refund reconciles net spend', function () {
    [$tenant, $branch, $kacchi, $customer] = correctiveWorld();
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'points_delta' => 300, 'reason' => 'earn']);

    $item = correctiveProduct($tenant, 100000, 'Refund Item');
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $item->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'C', '+8801712345678', true, $customer);
    $invoice = app(BillingActions::class)->issueForOrder($order, null, null, null, 100);
    correctivePay($branch, $invoice);

    $earned = intdiv($invoice->total_minor, 10000);
    expect(app(LoyaltyService::class)->balance($customer))->toBe(200 + $earned);

    // Half refund: earn reconciles to the net-spend target
    // (whole ৳100s of net collected money, QA round 6), while
    // redeemed points restore proportionally.
    correctiveRefund($branch, $invoice->fresh(), intdiv($invoice->total_minor, 2));
    $retained = intdiv($invoice->total_minor - intdiv($invoice->total_minor, 2), 10000);
    $expectedAfterHalf = 200 + $retained
        + intdiv(100 * intdiv($invoice->total_minor, 2), $invoice->total_minor);
    expect(app(LoyaltyService::class)->balance($customer))->toBe($expectedAfterHalf)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0);

    // Refund the rest: everything reverses.
    correctiveRefund($branch, $invoice->fresh(), $invoice->total_minor - intdiv($invoice->total_minor, 2));
    expect(app(LoyaltyService::class)->balance($customer))->toBe(300)
        ->and($invoice->fresh()->status)->toBe('refunded')
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0);
});

test('zero-total invoice is settled, earns nothing and can be reviewed once completed', function () {
    [$tenant, $branch, $kacchi, $customer] = correctiveWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'C', '+8801712345678', true, $customer);
    $invoice = app(BillingActions::class)->issueForOrder($order, 10000);

    expect($invoice->total_minor)->toBe(0)
        ->and($invoice->status)->toBe('paid')
        ->and($invoice->balance_minor_cache)->toBe(0);

    app(LoyaltyService::class)->earnForPaidInvoice($invoice->fresh());
    expect(app(LoyaltyService::class)->balance($customer))->toBe(0);

    $order->forceFill(['order_status' => 'completed', 'fulfilment_status' => 'completed'])->save();
    $review = app(ReviewService::class)->review($customer, $order->fresh(), 4, 'Free but great');
    expect($review->rating)->toBe(4);
});

// ---- 3. Reservation concurrency ----

test('cancelled reservations cannot be seated and seated ones cannot be cancelled', function () {
    [$tenant, $branch] = correctiveWorld();
    $actions = app(ReservationActions::class);
    $reservation = $actions->book($branch, 'Guest', '+8801712345678', 2, now()->addHours(3));
    $actions->cancel($reservation);

    expect(fn () => $actions->seat($reservation->fresh(), null))->toThrow(ValidationException::class)
        ->and(fn () => $actions->cancel($reservation->fresh()))->toThrow(ValidationException::class);
});

test('simultaneous bookings for the last table confirm exactly once', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        test()->markTestSkipped('PostgreSQL + pcntl required for genuine concurrency tests.');
    }

    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    DiningTable::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'name' => 'ONLY-'.uniqid(), 'zone' => 'main', 'capacity' => 4, 'seats' => 4, 'status' => 'free',
    ]);
    $GLOBALS['corrective_tenant_id'] = $tenant->id;

    $reservedFor = now()->addDay()->setTime(19, 0);
    $results = runConcurrently2c(2, function (int $i) use ($tenant, $branch, $reservedFor) {
        app(TenantContext::class)->set(Tenant::findOrFail($tenant->id));
        try {
            app(ReservationActions::class)->book(
                Branch::findOrFail($branch->id), 'Racer '.$i, '+880171234567'.$i, 2, $reservedFor,
            );

            return 'ok';
        } catch (ValidationException) {
            return 'refused';
        }
    });

    sort($results);
    expect($results)->toBe(['ok', 'refused'])
        ->and(Reservation::withoutTenantScope()->where('tenant_id', $tenant->id)->where('status', 'confirmed')->count())->toBe(1);

    // Clean up committed concurrency data.
    DB::commit();
    foreach (['reservations', 'waitlist_entries', 'table_session_events', 'table_sessions', 'tables', 'tenant_settings', 'branches'] as $table) {
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
            DB::table($table)->where('tenant_id', $tenant->id)->delete();
        }
    }
    DB::table('tenants')->where('id', $tenant->id)->delete();
    DB::beginTransaction();
});

// ---- 4. Authentication ----

test('a replacement otp invalidates the previous code and attempts are capped', function () {
    [$tenant] = correctiveWorld();
    $fake = new class implements OtpSender
    {
        /** @var list<string> */
        public array $codes = [];

        public function send(string $phone, string $code): void
        {
            $this->codes[] = $code;
        }
    };
    app()->instance(OtpSender::class, $fake);
    $otp = app(OtpService::class);

    $otp->issue($tenant->id, '+8801712345678');
    $otp->issue($tenant->id, '+8801712345678');
    [$first, $second] = $fake->codes;

    expect($otp->verify($tenant->id, '+8801712345678', $first))->toBeFalse()
        ->and($otp->verify($tenant->id, '+8801712345678', $second))->toBeTrue()
        ->and($otp->verify($tenant->id, '+8801712345678', $second))->toBeFalse();

    // Five wrong guesses burn the code even for the right guess.
    $otp->issue($tenant->id, '+8801712345678');
    $third = $fake->codes[2];
    for ($i = 0; $i < 5; $i++) {
        expect($otp->verify($tenant->id, '+8801712345678', '000000'))->toBeFalse();
    }
    expect($otp->verify($tenant->id, '+8801712345678', $third))->toBeFalse();
});

test('concurrent otp verification succeeds exactly once', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        test()->markTestSkipped('PostgreSQL + pcntl required for genuine concurrency tests.');
    }

    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);
    $fake = new class implements OtpSender
    {
        public ?string $code = null;

        public function send(string $phone, string $code): void
        {
            $this->code = $code;
        }
    };
    app()->instance(OtpSender::class, $fake);
    app(OtpService::class)->issue($tenant->id, '+8801712345678');
    $code = $fake->code;

    $results = runConcurrently2c(2, function () use ($tenant, $code) {
        app(TenantContext::class)->set(Tenant::findOrFail($tenant->id));

        return app(OtpService::class)->verify($tenant->id, '+8801712345678', $code) ? 'ok' : 'refused';
    });

    sort($results);
    expect($results)->toBe(['ok', 'refused']);

    DB::commit();
    DB::table('customer_otps')->where('tenant_id', $tenant->id)->delete();
    DB::table('tenants')->where('id', $tenant->id)->delete();
    DB::beginTransaction();
});

test('password login is rate limited', function () {
    [$tenant] = correctiveWorld();
    $component = Livewire::test(CustomerAuth::class, ['tenant' => 'dhaka-darbar'])
        ->set('phone', '01712345678')->set('password', 'wrong-password');

    for ($i = 0; $i < 5; $i++) {
        $component->call('loginWithPassword');
    }
    $component->call('loginWithPassword')
        ->assertSet('notice', 'অনেকবার চেষ্টা হয়েছে। এক মিনিট অপেক্ষা করুন।');
});

test('production otp senders fail closed', function () {
    expect(fn () => (new UnconfiguredOtpSender)->send('+8801712345678', '123456'))
        ->toThrow(RuntimeException::class);

    $app = app();
    $app->detectEnvironment(fn () => 'production');
    try {
        expect(fn () => (new LogOtpSender)->send('+8801712345678', '123456'))
            ->toThrow(RuntimeException::class);
    } finally {
        $app->detectEnvironment(fn () => 'testing');
    }
});

// ---- 5. Authorization ----

test('online cash collection requires billing.charge', function () {
    [$tenant, $branch, $kacchi, $customer] = correctiveWorld();
    $order = app(OnlineCheckout::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), 'takeaway', 'C', '+8801712345678', $customer, null, null, null, 0);

    $waiterMembership = TenantMembership::query()->where('tenant_id', $tenant->id)->where('role', 'waiter')->first();
    if ($waiterMembership === null) {
        test()->markTestSkipped('Seeded waiter membership missing.');
    }
    test()->actingAs($waiterMembership->user);
    app(TenantContext::class)->set($tenant);
    app(TenantContext::class)->setMembership($waiterMembership);
    app(TenantContext::class)->setBranch($branch);

    // Direct component call surfaces the 403; also prove no
    // payment was recorded for the order.
    $board = new OnlineOrdersBoard;
    expect(fn () => $board->collectCash($order->id))
        ->toThrow(HttpException::class)
        ->and($order->invoices()->firstOrFail()->balance_minor_cache)->toBeGreaterThan(0);
});

test('delivery zone and review policies enforce role, tenant and branch', function () {
    [$tenant, $branch] = correctiveWorld();
    $zone = DeliveryZone::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name_en' => 'Test Zone', 'fee_minor' => 6000, 'min_order_minor' => 30000, 'is_active' => true]);

    $manager = TenantMembership::query()->where('tenant_id', $tenant->id)->where('role', 'manager')->firstOrFail();
    $cashier = TenantMembership::query()->where('tenant_id', $tenant->id)->where('role', 'cashier')->firstOrFail();

    $zonePolicy = new DeliveryZonePolicy;
    $reviewPolicy = new ReviewPolicy;

    app(TenantContext::class)->set($tenant);
    app(TenantContext::class)->setMembership($manager);
    expect($zonePolicy->update($manager->user, $zone))->toBeTrue()
        ->and($zonePolicy->viewAny($cashier->user))->toBeFalse()
        ->and($reviewPolicy->create($manager->user))->toBeFalse()
        ->and($reviewPolicy->delete($manager->user, new Review(['tenant_id' => $tenant->id, 'branch_id' => $branch->id])))->toBeFalse();

    // Branch-assigned manager cannot touch another branch's zone.
    $otherBranch = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Other', 'slug' => 'other-'.uniqid(), 'is_active' => true]);
    $manager->forceFill(['branch_id' => $otherBranch->id])->save();
    app(TenantContext::class)->setMembership($manager->fresh());
    expect($zonePolicy->update($manager->user, $zone))->toBeFalse();
});

// ---- 6. Order lifecycle ----

test('online completion requires served items and settled payment', function () {
    [$tenant, $branch, $kacchi, $customer] = correctiveWorld();
    $order = app(OnlineCheckout::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), 'takeaway', 'C', '+8801712345678', $customer, null, null, null, 0);

    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    test()->actingAs($owner);
    app(TenantContext::class)->set($tenant);
    app(TenantContext::class)->setMembership($owner->memberships()->where('tenant_id', $tenant->id)->firstOrFail());
    app(TenantContext::class)->setBranch($branch);

    // Serve everything but leave the bill unpaid.
    $kitchen = app(KitchenActions::class);
    foreach ($order->kitchenTickets as $ticket) {
        foreach ($ticket->items as $item) {
            $kitchen->startItem($item);
            $kitchen->readyItem($item->fresh());
            $kitchen->serveItem($item->fresh());
        }
    }

    Livewire::test(OnlineOrdersBoard::class)
        ->call('complete', $order->id)
        ->assertSet('notice', 'Collect payment for order #'.$order->id.' before completing it.');
    expect($order->fresh()->order_status)->not->toBe('completed');

    Livewire::test(OnlineOrdersBoard::class)
        ->call('collectCash', $order->id)
        ->call('complete', $order->id);
    expect($order->fresh()->order_status)->toBe('completed');
});

// ---- 7. Reporting reconciliation ----

test('item revenue reconciles with financial records and excludes voided and cancelled', function () {
    [$tenant, $branch, $kacchi, $customer] = correctiveWorld();
    $service = app(ReportsService::class);
    $today = Carbon::parse(BusinessDate::forBranch($branch));

    // A paid order, a voided-invoice order, and a cancelled order.
    $paid = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 2]], (string) Str::uuid(), null, null, 'pos');
    $paidInvoice = app(BillingActions::class)->issueForOrder($paid);
    correctivePay($branch, $paidInvoice);

    $voided = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 7]], (string) Str::uuid(), null, null, 'pos');
    $voidedInvoice = app(BillingActions::class)->issueForOrder($voided);
    $actor = TenantMembership::query()->where('tenant_id', $tenant->id)->firstOrFail();
    app(BillingActions::class)->voidInvoice($voidedInvoice, 'corrective', $actor);

    $cancelled = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 9]], (string) Str::uuid(), null, null, 'pos');
    $cancelled->forceFill(['order_status' => 'cancelled'])->save();

    // Refund half of the paid invoice.
    correctiveRefund($branch, $paidInvoice->fresh(), intdiv($paidInvoice->total_minor, 2));

    $items = $service->itemSales($branch, $today, $today);
    $financial = $service->financial($branch, $today, $today)->first();

    // Independent expectation: sum over non-voided invoices of
    // (subtotal − discount) minus each invoice's food share of
    // its paid refunds.
    $expected = 0;
    $invoices = Invoice::query()->where('branch_id', $branch->id)->whereDate('business_date', $today)->where('status', '!=', 'voided')->get();
    foreach ($invoices as $invoice) {
        $foodNet = (int) $invoice->subtotal_minor - (int) $invoice->discount_minor;
        $refunded = (int) $invoice->refunds()->where('status', 'paid')->sum('amount_minor');
        $foodShare = $invoice->total_minor > 0 ? intdiv($refunded * $foodNet, (int) $invoice->total_minor) : 0;
        $expected += $foodNet - $foodShare;
    }

    expect((int) $items->sum('revenue'))->toBe($expected)
        ->and((int) $financial->refunded)->toBeGreaterThanOrEqual(intdiv($paidInvoice->total_minor, 2))
        ->and((int) $financial->net_total)->toBe((int) $financial->total - (int) $financial->refunded);

    // The voided order's 7 kacchi never appear as sales.
    $kacchiRow = $items->firstWhere('name_snapshot_en', 'Mutton Kacchi Biryani');
    $validQty = (int) DB::table('invoice_lines')
        ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
        ->join('order_items', 'order_items.id', '=', 'invoice_lines.order_item_id')
        ->where('invoices.branch_id', $branch->id)
        ->where('invoices.status', '!=', 'voided')
        ->where('order_items.product_id', $kacchi->id)
        ->sum('invoice_lines.qty');
    expect((int) $kacchiRow->qty)->toBe($validQty);
});

test('peak hours use branch-local time and separate placed from sales', function () {
    [$tenant, $branch, $kacchi] = correctiveWorld();
    $service = app(ReportsService::class);
    // Isolated past business date: seeded demo orders are created "today"
    // at the current local hour, so asserting on today makes this test
    // fail whenever CI runs at the asserted empty hour (e.g. 07:00 Dhaka).
    $day = Carbon::parse(BusinessDate::forBranch($branch))->subDays(30);

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'pos');
    $order->forceFill([
        'business_date' => $day->toDateString(),
        'placed_at' => $day->copy()->setTimezone('Asia/Dhaka')->setTime(13, 15)->utc(),
    ])->save();
    $invoice = app(BillingActions::class)->issueForOrder($order);
    $invoice->forceFill([
        'business_date' => $day->toDateString(),
        'issued_at' => $day->copy()->setTimezone('Asia/Dhaka')->setTime(13, 20)->utc(),
    ])->save();

    $peak = $service->peakHours($branch, $day, $day);
    // 13:00 Asia/Dhaka is 07:00 UTC: branch-local bucketing must put the
    // order/invoice in hour 13, never in the UTC hour 7.
    expect($peak->firstWhere('hour', 13)->orders)->toBe(1)
        ->and($peak->firstWhere('hour', 13)->revenue)->toBe($invoice->total_minor)
        ->and($peak->firstWhere('hour', 7)->orders)->toBe(0)
        ->and($peak->firstWhere('hour', 7)->revenue)->toBe(0);
});

// ---- 8. Financial transparency ----

test('tracking page shows every financial component and reconciles', function () {
    [$tenant, $branch, $kacchi, $customer] = correctiveWorld();
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'inclusive');
    $zone = DeliveryZone::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name_en' => 'Dhanmondi', 'name_bn' => 'ধানমন্ডি', 'fee_minor' => 6000, 'min_order_minor' => 30000, 'is_active' => true]);
    LoyaltyTransaction::create(['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'points_delta' => 100, 'reason' => 'earn']);

    $order = app(OnlineCheckout::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 2]], (string) Str::uuid(), 'delivery', 'Corrective', '+8801712345678', $customer, $zone, 'House 1, Dhanmondi', null, 100);
    $invoice = $order->invoices()->firstOrFail();

    $recomputed = $invoice->subtotal_minor - $invoice->discount_minor + $invoice->service_charge_minor
        + ($invoice->vat_mode_snapshot === 'inclusive' ? 0 : $invoice->vat_minor) + $invoice->delivery_fee_minor;
    expect($recomputed)->toBe($invoice->total_minor)
        ->and($invoice->service_charge_minor)->toBeGreaterThan(0);

    test()->get('/r/dhaka-darbar/order/'.$order->tracking_token)
        ->assertOk()
        ->assertSee('সার্ভিস চার্জ')
        ->assertSee('ডেলিভারি চার্জ')
        ->assertSee('লয়ালটি ছাড়')
        ->assertSee('৳'.number_format($invoice->total_minor / 100, 2));
});
