<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Actions\CashActions;
use App\Modules\Billing\Models\CashRegister;
use App\Modules\Billing\Models\CashRegisterSession;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Refund;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Models\Recipe;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Kitchen\Models\KitchenTicketItem;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\OrderActions;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Livewire\OnlineOrdersBoard;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Ordering\Models\ServiceRequest;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Genuine PostgreSQL concurrency tests (Phase 2B corrective pass):
 * real parallel processes race duplicate QR submissions,
 * simultaneous session opening and duplicate service requests.
 * Skipped unless running on PostgreSQL with pcntl available.
 */
function concurrencyWorld(): array
{
    // A dedicated factory tenant: concurrency tests commit their
    // data for the forked children, so nothing here may touch the
    // shared seeded demo data. afterEach deletes the tenant again.
    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $kacchi = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name_en' => 'Concurrency Kacchi', 'price_minor' => 52000, 'station' => 'kitchen']);
    $table = DiningTable::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'name' => 'TC-'.uniqid(), 'zone' => 'main', 'capacity' => 4, 'status' => 'free',
    ]);

    $GLOBALS['concurrency_tenant_id'] = $tenant->id;

    return [$tenant, $table, $kacchi];
}

/**
 * Run $work in $count forked children (each with its own database
 * connection) and return their string results.
 *
 * @param  callable(int): string  $work
 * @return list<string>
 */
function runConcurrently(int $count, callable $work): array
{
    // Forked children need committed seed data and must never share
    // the parent's PDO socket: commit the test transaction, drop
    // the parent connection, and reconnect after the children exit.
    DB::commit();
    DB::disconnect();

    $dir = sys_get_temp_dir().'/dinevara-concurrency-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $pids = [];

    for ($i = 0; $i < $count; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            // Child: fresh connection, do the work, hard-exit so no
            // test-framework teardown runs in the child.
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
    DB::beginTransaction(); // restore RefreshDatabase's expected state

    $results = [];
    for ($i = 0; $i < $count; $i++) {
        $results[] = (string) @file_get_contents("{$dir}/{$i}.txt");
        @unlink("{$dir}/{$i}.txt");
    }
    @rmdir($dir);

    return $results;
}

beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required for genuine concurrency tests.');
    }
});

afterEach(function () {
    $tenantId = $GLOBALS['concurrency_tenant_id'] ?? null;
    if (! $tenantId) {
        return;
    }
    // Committed concurrency data must not leak into other tests:
    // delete the whole tenant in FK-safe order.
    DB::commit();
    foreach (['service_requests', 'kitchen_ticket_items', 'kitchen_tickets', 'order_item_modifiers', 'order_items', 'orders', 'recipe_versions', 'recipe_version_lines', 'modifier_recipe_effects', 'recipes', 'ingredients', 'table_session_events', 'table_sessions', 'tables', 'branch_products', 'products', 'categories', 'tenant_settings', 'branches'] as $table) {
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
            DB::table($table)->where('tenant_id', $tenantId)->delete();
        }
    }
    DB::table('tenants')->where('id', $tenantId)->delete();
    $GLOBALS['concurrency_tenant_id'] = null;
    DB::beginTransaction(); // restore RefreshDatabase's expected state
});

test('concurrent duplicate qr submissions create exactly one order', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $session = app(TableSessionActions::class)->open($table, 2, null, 'qr');
    $key = 'concurrency-qr-'.uniqid();
    $branch = $table->branch;

    $results = runConcurrently(4, function () use ($branch, $kacchi, $key, $session) {
        $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], $key, $session->fresh(), null, 'qr');

        return 'order:'.$order->id;
    });

    $orderIds = array_unique(array_map(fn ($r) => str_replace('order:', '', $r), $results));
    expect(Order::query()->where('idempotency_key', $key)->count())->toBe(1)
        ->and($orderIds)->toHaveCount(1);

    // Exactly one kitchen ticket set was created for the order.
    $order = Order::query()->where('idempotency_key', $key)->firstOrFail();
    expect($order->kitchenTickets)->toHaveCount(1)
        ->and($order->kitchenTickets->first()->items)->toHaveCount(1);
});

test('simultaneous session opening yields exactly one active session', function () {
    [$tenant, $table] = concurrencyWorld();

    $results = runConcurrently(4, function () use ($table) {
        try {
            $session = app(TableSessionActions::class)->open($table->fresh(), 2, null, 'staff');

            return 'opened:'.$session->id;
        } catch (ValidationException) {
            return 'rejected';
        }
    });

    $active = TableSession::query()->where('table_id', $table->id)->whereIn('status', TableSession::ACTIVE_STATUSES)->count();
    expect($active)->toBe(1)
        ->and(collect($results)->filter(fn ($r) => str_starts_with($r, 'opened:')))->toHaveCount(1);
});

test('concurrent duplicate service requests yield exactly one open row', function () {
    [$tenant, $table] = concurrencyWorld();
    $session = app(TableSessionActions::class)->open($table, 2, null, 'qr');

    $results = runConcurrently(4, function () use ($session) {
        $request = ServiceRequest::openFor($session->fresh(), 'waiter');

        return 'request:'.$request->id;
    });

    $ids = array_unique(array_map(fn ($r) => str_replace('request:', '', $r), $results));
    expect(ServiceRequest::where('table_session_id', $session->id)->where('type', 'waiter')->whereIn('status', ['open', 'acknowledged'])->count())->toBe(1)
        ->and($ids)->toHaveCount(1);
});

test('concurrent order placement cannot strand uninvoiced items on a closed session', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');

    // Settle the session completely: order, serve, invoice, pay.
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'closure-race-seed-'.uniqid(), $session);
    foreach ($order->kitchenTickets as $ticket) {
        foreach ($ticket->items as $ticketItem) {
            app(KitchenActions::class)->startItem($ticketItem);
            app(KitchenActions::class)->readyItem($ticketItem->fresh());
            app(KitchenActions::class)->serveItem($ticketItem->fresh());
        }
    }
    $invoice = app(BillingActions::class)->issueForSession($session);
    app(BillingActions::class)->recordPayment(
        $branch, 'card', $invoice->total_minor, [$invoice->id => $invoice->total_minor], 'closure-race-pay-'.uniqid(),
    );

    // Race: one child closes, the other places a new order. The
    // session row lock serializes them — either the order lands
    // first and closure is blocked by the coverage guard, or
    // closure lands first and order placement is rejected.
    $results = runConcurrently(2, function (int $i) use ($branch, $kacchi, $session) {
        app(TenantContext::class)->set($session->tenant()->firstOrFail());
        try {
            if ($i === 0) {
                app(TableSessionActions::class)->close($session->fresh(), null);

                return 'closed';
            }
            app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'closure-race-order-'.uniqid(), $session->fresh());

            return 'ordered';
        } catch (ValidationException) {
            return 'rejected';
        }
    });

    sort($results);
    $fresh = $session->fresh();
    // Exactly one side wins; never both, never neither.
    expect(in_array($results, [['closed', 'rejected'], ['ordered', 'rejected']], true))->toBeTrue();
    if ($fresh->status === 'closed') {
        expect($fresh->hasCompleteFinancialCoverage())->toBeTrue();
    } else {
        expect($fresh->hasCompleteFinancialCoverage())->toBeFalse();
    }
});

test('concurrent session closure and single-order invoicing serialize without deadlock or stranded items', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');

    // Served but uninvoiced dining order.
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'invoice-race-seed-'.uniqid(), $session);
    foreach ($order->kitchenTickets as $ticket) {
        foreach ($ticket->items as $ticketItem) {
            app(KitchenActions::class)->startItem($ticketItem);
            app(KitchenActions::class)->readyItem($ticketItem->fresh());
            app(KitchenActions::class)->serveItem($ticketItem->fresh());
        }
    }

    // Race: one child closes the session, the other invoices the
    // single order and pays it. issueForOrder must take the
    // session lock before order/item locks (same order as
    // close), so the two serialize: either invoicing+payment
    // lands first and closure then succeeds, or closure is
    // rejected by the coverage guard and invoicing proceeds.
    // Never a deadlock, never a closed session with uncovered
    // items, never an unpaid stranded invoice.
    $results = runConcurrently(2, function (int $i) use ($branch, $order, $session) {
        app(TenantContext::class)->set($session->tenant()->firstOrFail());
        try {
            if ($i === 0) {
                app(TableSessionActions::class)->close($session->fresh(), null);

                return 'closed';
            }
            $invoice = app(BillingActions::class)->issueForOrder($order->fresh());
            app(BillingActions::class)->recordPayment(
                $branch, 'card', $invoice->total_minor,
                [$invoice->id => $invoice->total_minor], 'invoice-race-pay-'.uniqid(),
            );

            return 'invoiced-paid';
        } catch (ValidationException) {
            return 'rejected';
        }
    });

    sort($results);
    expect(in_array($results, [['closed', 'invoiced-paid'], ['invoiced-paid', 'rejected']], true))->toBeTrue();

    $fresh = $session->fresh();
    expect($fresh->hasCompleteFinancialCoverage())->toBeTrue()
        ->and($fresh->hasUnpaidInvoices())->toBeFalse();
    if ($fresh->status === 'closed') {
        expect($results)->toContain('closed');
    }
});

test('concurrent refund payments keep invoice cache status version and loyalty consistent', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');
    $customer = Customer::create([
        'tenant_id' => $tenant->id, 'name' => 'Refund Race Guest', 'phone' => '+8801712345678',
    ]);
    $order = app(PlaceOrder::class)->execute(
        $branch, [['product_id' => $kacchi->id, 'qty' => 2]], 'refund-race-seed-'.uniqid(),
        $session, null, 'pos', 'dine_in', 'Refund Race Guest', '+8801712345678', true, $customer,
    );
    foreach ($order->kitchenTickets as $ticket) {
        foreach ($ticket->items as $ticketItem) {
            app(KitchenActions::class)->startItem($ticketItem);
            app(KitchenActions::class)->readyItem($ticketItem->fresh());
            app(KitchenActions::class)->serveItem($ticketItem->fresh());
        }
    }

    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($session);
    $payment = $billing->recordPayment(
        $branch, 'card', $invoice->total_minor,
        [$invoice->id => $invoice->total_minor], 'refund-race-pay-'.uniqid(),
    );
    $earned = (int) LoyaltyTransaction::query()
        ->where('invoice_id', $invoice->id)->where('reason', 'earn')->sum('points_delta');
    expect($earned)->toBeGreaterThan(0);
    $versionAfterPayment = $invoice->fresh()->version;

    $manager = TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create([
            'name' => 'Refund Race Manager', 'email' => 'refund-race-'.uniqid().'@test.local', 'password' => 'password',
        ])->id,
        'role' => 'manager', 'status' => 'active', 'branch_id' => $branch->id,
    ]);
    $half = intdiv($invoice->total_minor, 2);
    $refunds = [];
    foreach ([$half, $invoice->total_minor - $half] as $amount) {
        $refund = $billing->requestRefund($manager, $payment, $invoice, $amount, 'guest_complaint', (string) Str::uuid());
        $billing->approveRefund($refund, $manager);
        $refunds[] = $refund->id;
    }

    // Timing amplifier (genuine connections, real locking): a
    // trigger pauses each refund-row update briefly so both
    // transactions are inside payRefund() at once. Without an
    // invoice row lock both refreshPaymentCache() calls read
    // only their own refund and the last writer leaves a stale
    // paid cache/status; with the lock they serialize and the
    // final refresh sees both refunds.
    DB::statement('CREATE OR REPLACE FUNCTION dinevara_refund_race_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_refund_race_sleep ON refunds');
    DB::statement("CREATE TRIGGER dinevara_refund_race_sleep BEFORE UPDATE OF status ON refunds FOR EACH ROW WHEN (NEW.status = 'paid') EXECUTE FUNCTION dinevara_refund_race_sleep()");

    try {
        $results = runConcurrently(2, function (int $i) use ($refunds, $tenant, $manager) {
            app(TenantContext::class)->set($tenant->fresh());
            $refund = Refund::query()->findOrFail($refunds[$i]);
            app(BillingActions::class)->payRefund($manager->fresh(), $refund);

            return 'paid:'.$refund->id;
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_refund_race_sleep ON refunds');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_refund_race_sleep()');
    }

    sort($results);
    expect($results)->toBe(['paid:'.$refunds[0], 'paid:'.$refunds[1]]);

    $fresh = $invoice->fresh();
    expect($fresh->status)->toBe('refunded')
        ->and($fresh->paid_minor_cache)->toBe(0)
        ->and($fresh->balance_minor_cache)->toBe(0)
        ->and($fresh->version)->toBe($versionAfterPayment + 2)
        ->and((int) $fresh->refunds()->where('status', 'paid')->sum('amount_minor'))->toBe($invoice->total_minor)
        // Loyalty fully reversed exactly once across both refunds.
        ->and(-(int) LoyaltyTransaction::query()
            ->where('invoice_id', $invoice->id)->where('reason', 'earn_reversal')->sum('points_delta'))->toBe($earned)
        ->and(app(LoyaltyService::class)->balance($customer->fresh()))->toBe(0);
});

/** Helper: paid takeaway invoice earning loyalty for $customer. */
function concurrencyPaidInvoice($tenant, $branch, $product, $customer, string $label): array
{
    $order = app(PlaceOrder::class)->execute(
        $branch, [['product_id' => $product->id, 'qty' => 2]], $label.'-order-'.uniqid(),
        null, null, 'pos', 'takeaway', $customer->name, $customer->phone, true, $customer,
    );
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForOrder($order);
    $payment = $billing->recordPayment(
        $branch, 'card', $invoice->total_minor,
        [$invoice->id => $invoice->total_minor], $label.'-pay-'.uniqid(),
    );

    return [$order, $invoice->fresh(), $payment];
}

function concurrencyManager($tenant, $branch): TenantMembership
{
    return TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create([
            'name' => 'Concurrency Manager', 'email' => 'conc-mgr-'.uniqid().'@test.local', 'password' => 'password',
        ])->id,
        'role' => 'manager', 'status' => 'active', 'branch_id' => $branch->id,
    ]);
}

/**
 * QA round 3 loyalty P2: simultaneous refunds on DIFFERENT
 * invoices of one customer must not leave a stale
 * loyalty_points_cache. Ledger is authoritative; cache must
 * equal ledger SUM after both settle.
 */
test('simultaneous refunds on separate invoices keep loyalty cache equal to ledger', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $customer = Customer::create([
        'tenant_id' => $tenant->id, 'name' => 'Loyalty Race Guest', 'phone' => '+8801712345679',
    ]);
    [, $invoiceA, $paymentA] = concurrencyPaidInvoice($tenant, $branch, $kacchi, $customer, 'loyalty-a');
    [, $invoiceB, $paymentB] = concurrencyPaidInvoice($tenant, $branch, $kacchi, $customer, 'loyalty-b');
    $earned = (int) LoyaltyTransaction::query()->where('customer_id', $customer->id)->where('reason', 'earn')->sum('points_delta');
    expect($earned)->toBeGreaterThan(0)
        ->and($customer->fresh()->loyalty_points_cache)->toBe($earned);

    $billing = app(BillingActions::class);
    $manager = concurrencyManager($tenant, $branch);
    $refundIds = [];
    foreach ([[$paymentA, $invoiceA], [$paymentB, $invoiceB]] as [$payment, $invoice]) {
        $refund = $billing->requestRefund($manager, $payment, $invoice, $invoice->total_minor, 'guest_complaint', (string) Str::uuid());
        $billing->approveRefund($refund, $manager);
        $refundIds[] = $refund->id;
    }

    // Timing amplifier: pause each earn-reversal journal insert
    // so both refund transactions overlap inside the loyalty
    // reversal. Without a customer row lock each computes the
    // cache from a ledger missing the other's reversal.
    DB::statement('CREATE OR REPLACE FUNCTION dinevara_loyalty_race_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_loyalty_race_sleep ON loyalty_transactions');
    DB::statement("CREATE TRIGGER dinevara_loyalty_race_sleep BEFORE INSERT ON loyalty_transactions FOR EACH ROW WHEN (NEW.reason = 'earn_reversal') EXECUTE FUNCTION dinevara_loyalty_race_sleep()");

    try {
        $results = runConcurrently(2, function (int $i) use ($refundIds, $tenant, $manager) {
            app(TenantContext::class)->set($tenant->fresh());
            app(BillingActions::class)->payRefund($manager->fresh(), Refund::query()->findOrFail($refundIds[$i]));

            return 'paid';
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_loyalty_race_sleep ON loyalty_transactions');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_loyalty_race_sleep()');
    }

    expect($results)->toBe(['paid', 'paid'])
        ->and($invoiceA->fresh()->status)->toBe('refunded')
        ->and($invoiceB->fresh()->status)->toBe('refunded')
        ->and(app(LoyaltyService::class)->balance($customer->fresh()))->toBe(0)
        ->and($customer->fresh()->loyalty_points_cache)->toBe(0);
});

/**
 * Earn, refund-reversal and redeem overlapping on one customer:
 * final cache must equal the ledger, with no deadlock.
 */
test('overlapping earn refund and redeem keep loyalty cache equal to ledger', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $customer = Customer::create([
        'tenant_id' => $tenant->id, 'name' => 'Overlap Guest', 'phone' => '+8801712345680',
        'loyalty_points_cache' => 200,
    ]);
    LoyaltyTransaction::create([
        'tenant_id' => $tenant->id, 'customer_id' => $customer->id,
        'points_delta' => 200, 'reason' => 'earn',
    ]);

    // A: paid (earns 10), full refund approved. B: issued, unpaid
    // (payment will earn 10). C: order to bill redeeming 100.
    [, $invoiceA, $paymentA] = concurrencyPaidInvoice($tenant, $branch, $kacchi, $customer, 'overlap-a');
    $orderB = app(PlaceOrder::class)->execute(
        $branch, [['product_id' => $kacchi->id, 'qty' => 2]], 'overlap-b-order-'.uniqid(),
        null, null, 'pos', 'takeaway', $customer->name, $customer->phone, true, $customer,
    );
    $orderC = app(PlaceOrder::class)->execute(
        $branch, [['product_id' => $kacchi->id, 'qty' => 2]], 'overlap-c-order-'.uniqid(),
        null, null, 'pos', 'takeaway', $customer->name, $customer->phone, true, $customer,
    );
    $billing = app(BillingActions::class);
    $invoiceB = $billing->issueForOrder($orderB);
    $manager = concurrencyManager($tenant, $branch);
    $refund = $billing->requestRefund($manager, $paymentA, $invoiceA, $invoiceA->total_minor, 'guest_complaint', (string) Str::uuid());
    $billing->approveRefund($refund, $manager);
    expect(app(LoyaltyService::class)->balance($customer->fresh()))->toBe(210);

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_loyalty_race_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_loyalty_race_sleep ON loyalty_transactions');
    DB::statement('CREATE TRIGGER dinevara_loyalty_race_sleep BEFORE INSERT ON loyalty_transactions FOR EACH ROW EXECUTE FUNCTION dinevara_loyalty_race_sleep()');

    try {
        $results = runConcurrently(3, function (int $i) use ($tenant, $branch, $refund, $invoiceB, $orderC, $manager) {
            app(TenantContext::class)->set($tenant->fresh());
            $billing = app(BillingActions::class);
            if ($i === 0) {
                $billing->payRefund($manager->fresh(), Refund::query()->findOrFail($refund->id));

                return 'refunded';
            }
            if ($i === 1) {
                $invoice = Invoice::query()->findOrFail($invoiceB->id);
                $billing->recordPayment($branch, 'card', $invoice->total_minor, [$invoice->id => $invoice->total_minor], 'overlap-b-pay-'.uniqid());

                return 'earned';
            }
            $billing->issueForOrder(Order::query()->findOrFail($orderC->id), null, null, null, 100);

            return 'redeemed';
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_loyalty_race_sleep ON loyalty_transactions');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_loyalty_race_sleep()');
    }

    sort($results);
    // 200 seed + 10 earn A - 10 reversal + 10 earn B - 100 redeem.
    expect($results)->toBe(['earned', 'redeemed', 'refunded'])
        ->and(app(LoyaltyService::class)->balance($customer->fresh()))->toBe(110)
        ->and($customer->fresh()->loyalty_points_cache)->toBe(110);
});

/**
 * QA round 3 BLOCKER A race: cancellation vs session issuance —
 * exactly one wins; never a cancelled order on a live invoice,
 * never an invoice for a cancelled order.
 */
test('cancellation racing session issuance yields exactly one winner', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'cancel-race-seed-'.uniqid(), $session);
    foreach ($order->kitchenTickets as $ticket) {
        foreach ($ticket->items as $ticketItem) {
            app(KitchenActions::class)->startItem($ticketItem);
            app(KitchenActions::class)->readyItem($ticketItem->fresh());
            app(KitchenActions::class)->serveItem($ticketItem->fresh());
        }
    }
    $version = $order->fresh()->version;

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_cancel_race_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_cancel_race_sleep ON orders');
    DB::statement("CREATE TRIGGER dinevara_cancel_race_sleep BEFORE UPDATE OF order_status ON orders FOR EACH ROW WHEN (NEW.order_status = 'cancelled') EXECUTE FUNCTION dinevara_cancel_race_sleep()");

    try {
        $results = runConcurrently(2, function (int $i) use ($tenant, $order, $session, $version) {
            app(TenantContext::class)->set($tenant->fresh());
            try {
                if ($i === 0) {
                    app(OrderActions::class)->cancel(Order::query()->findOrFail($order->id), $version, 'Race cancel');

                    return 'cancelled';
                }
                app(BillingActions::class)->issueForSession(TableSession::query()->findOrFail($session->id));

                return 'invoiced';
            } catch (ValidationException) {
                return 'rejected';
            }
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_cancel_race_sleep ON orders');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_cancel_race_sleep()');
    }

    sort($results);
    expect(in_array($results, [['cancelled', 'rejected'], ['invoiced', 'rejected']], true))->toBeTrue();
    $freshOrder = $order->fresh();
    $liveInvoices = Invoice::query()
        ->where('table_session_id', $session->id)->where('status', '!=', 'voided')->count();
    if ($freshOrder->order_status === 'cancelled') {
        expect($liveInvoices)->toBe(0)
            ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();
    } else {
        expect($liveInvoices)->toBe(1)
            ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();
    }
});

/**
 * QA round 4 P1-2 race: item void vs session issuance —
 * session -> order -> item hierarchy serializes them; never a
 * live invoice charging for a voided item, never a deadlock.
 */
test('item void racing session issuance never bills voided food', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 2]], 'void-race-seed-'.uniqid(), $session);
    $item = $order->items->first();

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_void_race_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_void_race_sleep ON order_items');
    DB::statement('CREATE TRIGGER dinevara_void_race_sleep BEFORE UPDATE OF voided_at ON order_items FOR EACH ROW WHEN (NEW.voided_at IS NOT NULL) EXECUTE FUNCTION dinevara_void_race_sleep()');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_void_race_sleep_inv ON invoices');
    DB::statement('CREATE TRIGGER dinevara_void_race_sleep_inv BEFORE INSERT ON invoices FOR EACH ROW EXECUTE FUNCTION dinevara_void_race_sleep()');

    try {
        $results = runConcurrently(2, function (int $i) use ($tenant, $item, $session) {
            app(TenantContext::class)->set($tenant->fresh());
            try {
                if ($i === 0) {
                    app(OrderActions::class)->voidItem(OrderItem::query()->findOrFail($item->id), 'Race void');

                    return 'voided';
                }
                app(BillingActions::class)->issueForSession(TableSession::query()->findOrFail($session->id));

                return 'invoiced';
            } catch (ValidationException) {
                return 'rejected';
            }
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_void_race_sleep ON order_items');
        DB::statement('DROP TRIGGER IF EXISTS dinevara_void_race_sleep_inv ON invoices');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_void_race_sleep()');
    }

    sort($results);
    expect(in_array($results, [['invoiced', 'rejected'], ['invoiced', 'voided'], ['rejected', 'voided']], true))->toBeTrue();
    $liveLines = DB::table('invoice_lines')
        ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
        ->where('invoice_lines.order_item_id', $item->id)
        ->where('invoices.status', '!=', 'voided')->count();
    if ($item->fresh()->voided_at !== null) {
        expect($liveLines)->toBe(0);
    } else {
        expect($liveLines)->toBe(1);
    }
});

/**
 * QA round 4 cash race: register close vs simultaneous cash
 * payment — the open-session row lock serializes them; a
 * captured cash payment is always inside the close-out
 * expected total, or rejected after close. Never in between.
 */
test('cash register close racing cash payment keeps expected cash consistent', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $cashier = concurrencyManager($tenant, $branch);
    $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Counter']);
    $cashSession = app(CashActions::class)->openRegister($register, 100000, $cashier);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'cash-race-order-'.uniqid(), null, null, 'pos', 'takeaway');
    $invoice = app(BillingActions::class)->issueForOrder($order);

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_cash_race_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_cash_race_sleep ON cash_register_sessions');
    DB::statement("CREATE TRIGGER dinevara_cash_race_sleep BEFORE UPDATE OF status ON cash_register_sessions FOR EACH ROW WHEN (NEW.status = 'closed') EXECUTE FUNCTION dinevara_cash_race_sleep()");
    DB::statement('DROP TRIGGER IF EXISTS dinevara_cash_race_sleep_pay ON payments');
    DB::statement('CREATE TRIGGER dinevara_cash_race_sleep_pay BEFORE INSERT ON payments FOR EACH ROW EXECUTE FUNCTION dinevara_cash_race_sleep()');

    try {
        $results = runConcurrently(2, function (int $i) use ($tenant, $branch, $invoice, $cashSession, $cashier) {
            app(TenantContext::class)->set($tenant->fresh());
            try {
                if ($i === 0) {
                    app(CashActions::class)->closeRegister(
                        CashRegisterSession::query()->findOrFail($cashSession->id),
                        100000, $cashier->fresh(),
                    );

                    return 'closed';
                }
                $inv = Invoice::query()->findOrFail($invoice->id);
                app(BillingActions::class)->recordPayment($branch, 'cash', $inv->total_minor, [$inv->id => $inv->total_minor], 'cash-race-pay-'.uniqid(), null, $inv->total_minor);

                return 'paid';
            } catch (ValidationException) {
                return 'rejected';
            }
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_cash_race_sleep ON cash_register_sessions');
        DB::statement('DROP TRIGGER IF EXISTS dinevara_cash_race_sleep_pay ON payments');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_cash_race_sleep()');
    }

    sort($results);
    expect(in_array($results, [['closed', 'paid'], ['closed', 'rejected']], true))->toBeTrue();
    $closed = $cashSession->fresh();
    expect($closed->status)->toBe('closed');
    $captured = (int) DB::table('payments')->where('cash_register_session_id', $closed->id)->where('status', 'captured')->sum('amount_minor');
    // Expected cash always reconciles with captured payments
    // attached to the closed session.
    expect($closed->expected_cash_minor)->toBe(100000 + $captured);
    if (in_array('paid', $results, true)) {
        expect($captured)->toBe($invoice->total_minor)
            ->and($invoice->fresh()->balance_minor_cache)->toBe(0);
    } else {
        expect($captured)->toBe(0)
            ->and($invoice->fresh()->balance_minor_cache)->toBe($invoice->total_minor);
    }
});

/**
 * QA round 4 locking: disjoint multi-invoice payments spanning
 * the same orders, allocations presented in opposite orders —
 * deterministic invoice -> order -> customer hierarchy, no
 * deadlock, aggregate order status correct.
 */
test('disjoint multi-invoice payments spanning same orders do not deadlock', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');
    $orderA = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'disjoint-a-'.uniqid(), $session);
    $orderB = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'disjoint-b-'.uniqid(), $session->fresh());
    $invoices = app(BillingActions::class)->splitEvenly($session->fresh(), 4);
    $ids = array_map(fn ($i) => $i->id, $invoices);
    $totals = [];
    foreach ($invoices as $invoice) {
        $totals[$invoice->id] = $invoice->total_minor;
    }

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_disjoint_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.2); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_disjoint_sleep ON payment_allocations');
    DB::statement('CREATE TRIGGER dinevara_disjoint_sleep BEFORE INSERT ON payment_allocations FOR EACH ROW EXECUTE FUNCTION dinevara_disjoint_sleep()');

    try {
        $results = runConcurrently(2, function (int $i) use ($tenant, $branch, $ids, $totals) {
            app(TenantContext::class)->set($tenant->fresh());
            // Opposite presentation order, disjoint invoice sets
            // whose lines span both orders.
            $mine = $i === 0 ? [$ids[2], $ids[0]] : [$ids[3], $ids[1]];
            $allocations = [];
            foreach ($mine as $id) {
                $allocations[$id] = $totals[$id];
            }
            app(BillingActions::class)->recordPayment($branch, 'card', array_sum($allocations), $allocations, 'disjoint-pay-'.$i.'-'.uniqid());

            return 'paid';
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_disjoint_sleep ON payment_allocations');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_disjoint_sleep()');
    }

    expect($results)->toBe(['paid', 'paid']);
    foreach ($invoices as $invoice) {
        expect($invoice->fresh()->balance_minor_cache)->toBe(0);
    }
    expect($orderA->fresh()->payment_status_cache)->toBe('paid')
        ->and($orderB->fresh()->payment_status_cache)->toBe('paid');
});

/** Cash refund vs register close: same session-lock hierarchy. */
test('cash register close racing cash refund keeps expected cash consistent', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $manager = concurrencyManager($tenant, $branch);
    $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Counter']);
    $cashSession = app(CashActions::class)->openRegister($register, 100000, $manager);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'cash-refund-race-order-'.uniqid(), null, null, 'pos', 'takeaway');
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForOrder($order);
    $payment = $billing->recordPayment($branch, 'cash', $invoice->total_minor, [$invoice->id => $invoice->total_minor], 'cash-refund-race-pay-'.uniqid(), null, $invoice->total_minor);
    $refund = $billing->requestRefund($manager, $payment, $invoice, $invoice->total_minor, 'guest_complaint', (string) Str::uuid());
    $billing->approveRefund($refund, $manager);

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_cash_refund_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_cash_refund_sleep ON cash_register_sessions');
    DB::statement("CREATE TRIGGER dinevara_cash_refund_sleep BEFORE UPDATE OF status ON cash_register_sessions FOR EACH ROW WHEN (NEW.status = 'closed') EXECUTE FUNCTION dinevara_cash_refund_sleep()");
    DB::statement('DROP TRIGGER IF EXISTS dinevara_cash_refund_sleep_r ON refunds');
    DB::statement("CREATE TRIGGER dinevara_cash_refund_sleep_r BEFORE UPDATE OF status ON refunds FOR EACH ROW WHEN (NEW.status = 'paid') EXECUTE FUNCTION dinevara_cash_refund_sleep()");

    try {
        $results = runConcurrently(2, function (int $i) use ($tenant, $cashSession, $manager, $refund) {
            app(TenantContext::class)->set($tenant->fresh());
            try {
                if ($i === 0) {
                    app(CashActions::class)->closeRegister(
                        CashRegisterSession::query()->findOrFail($cashSession->id),
                        100000, $manager->fresh(),
                    );

                    return 'closed';
                }
                app(BillingActions::class)->payRefund($manager->fresh(), Refund::query()->findOrFail($refund->id));

                return 'refunded';
            } catch (ValidationException) {
                return 'rejected';
            }
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_cash_refund_sleep ON cash_register_sessions');
        DB::statement('DROP TRIGGER IF EXISTS dinevara_cash_refund_sleep_r ON refunds');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_cash_refund_sleep()');
    }

    sort($results);
    expect(in_array($results, [['closed', 'refunded'], ['closed', 'rejected']], true))->toBeTrue();
    $closed = $cashSession->fresh();
    $paidRefunds = (int) DB::table('refunds')->where('cash_register_session_id', $closed->id)->where('status', 'paid')->sum('amount_minor');
    expect($closed->expected_cash_minor)->toBe(100000 + $invoice->total_minor - $paidRefunds);
});

/**
 * QA round 5 P1-3(a) race: KDS start vs item void — session ->
 * order -> item -> ticket-item hierarchy serializes them; a
 * voided item never advances, never a deadlock.
 */
test('kitchen start racing item void serializes without deadlock', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'kds-void-race-'.uniqid(), $session);
    $item = $order->items->first();
    $ticketItem = $order->kitchenTickets->first()->items->first();

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_kds_void_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_kds_void_sleep ON kitchen_ticket_items');
    DB::statement("CREATE TRIGGER dinevara_kds_void_sleep BEFORE UPDATE OF status ON kitchen_ticket_items FOR EACH ROW WHEN (NEW.status = 'preparing') EXECUTE FUNCTION dinevara_kds_void_sleep()");
    DB::statement('DROP TRIGGER IF EXISTS dinevara_kds_void_sleep_oi ON order_items');
    DB::statement('CREATE TRIGGER dinevara_kds_void_sleep_oi BEFORE UPDATE OF voided_at ON order_items FOR EACH ROW WHEN (NEW.voided_at IS NOT NULL) EXECUTE FUNCTION dinevara_kds_void_sleep()');

    try {
        $results = runConcurrently(2, function (int $i) use ($tenant, $item, $ticketItem) {
            app(TenantContext::class)->set($tenant->fresh());
            try {
                if ($i === 0) {
                    app(KitchenActions::class)->startItem(KitchenTicketItem::query()->findOrFail($ticketItem->id));

                    return 'started';
                }
                app(OrderActions::class)->voidItem(OrderItem::query()->findOrFail($item->id), 'Race void');

                return 'voided';
            } catch (ValidationException) {
                return 'rejected';
            }
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_kds_void_sleep ON kitchen_ticket_items');
        DB::statement('DROP TRIGGER IF EXISTS dinevara_kds_void_sleep_oi ON order_items');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_kds_void_sleep()');
    }

    sort($results);
    expect(in_array($results, [['rejected', 'voided'], ['started', 'voided']], true))->toBeTrue()
        ->and($item->fresh()->voided_at)->not->toBeNull();
    if ($results === ['rejected', 'voided']) {
        expect($ticketItem->fresh()->status)->toBe('queued');
    }
});

/**
 * QA round 5 P1-3(a) race: KDS serve vs session issuance —
 * both complete, coverage intact, no deadlock.
 */
test('kitchen serve racing session issuance completes without deadlock', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'kds-issue-race-'.uniqid(), $session);
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->startItem($ticketItem);
    app(KitchenActions::class)->readyItem($ticketItem->fresh());

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_kds_issue_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_kds_issue_sleep ON kitchen_ticket_items');
    DB::statement("CREATE TRIGGER dinevara_kds_issue_sleep BEFORE UPDATE OF status ON kitchen_ticket_items FOR EACH ROW WHEN (NEW.status = 'served') EXECUTE FUNCTION dinevara_kds_issue_sleep()");
    DB::statement('DROP TRIGGER IF EXISTS dinevara_kds_issue_sleep_inv ON invoices');
    DB::statement('CREATE TRIGGER dinevara_kds_issue_sleep_inv BEFORE INSERT ON invoices FOR EACH ROW EXECUTE FUNCTION dinevara_kds_issue_sleep()');

    try {
        $results = runConcurrently(2, function (int $i) use ($tenant, $ticketItem, $session) {
            app(TenantContext::class)->set($tenant->fresh());
            if ($i === 0) {
                app(KitchenActions::class)->serveItem(KitchenTicketItem::query()->findOrFail($ticketItem->id));

                return 'served';
            }
            app(BillingActions::class)->issueForSession(TableSession::query()->findOrFail($session->id));

            return 'invoiced';
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_kds_issue_sleep ON kitchen_ticket_items');
        DB::statement('DROP TRIGGER IF EXISTS dinevara_kds_issue_sleep_inv ON invoices');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_kds_issue_sleep()');
    }

    sort($results);
    expect($results)->toBe(['invoiced', 'served'])
        ->and($ticketItem->fresh()->status)->toBe('served')
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();
});

/**
 * QA round 5 P1-3(b) race: payment on a live split share vs
 * residual issuance on the same session/order — hierarchy
 * invoices -> orders -> branch (payment) and session -> orders
 * -> items -> branch (issuance) share the order-before-branch
 * edge, so the implicit branch FK KEY SHARE can no longer
 * deadlock against invoice numbering.
 */
test('payment racing residual issuance does not deadlock on branch lock', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'pay-issue-race-'.uniqid(), $session);
    $billing = app(BillingActions::class);
    $shares = $billing->splitEvenly($session->fresh(), 2);
    $manager = concurrencyManager($tenant, $branch);
    $billing->voidInvoice($shares[1], 'Guest left', $manager);

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_pay_issue_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_pay_issue_sleep ON payments');
    DB::statement('CREATE TRIGGER dinevara_pay_issue_sleep BEFORE INSERT ON payments FOR EACH ROW EXECUTE FUNCTION dinevara_pay_issue_sleep()');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_pay_issue_sleep_inv ON invoices');
    DB::statement('CREATE TRIGGER dinevara_pay_issue_sleep_inv BEFORE INSERT ON invoices FOR EACH ROW EXECUTE FUNCTION dinevara_pay_issue_sleep()');

    try {
        $results = runConcurrently(2, function (int $i) use ($tenant, $branch, $shares, $session) {
            app(TenantContext::class)->set($tenant->fresh());
            if ($i === 0) {
                $inv = Invoice::query()->findOrFail($shares[0]->id);
                app(BillingActions::class)->recordPayment($branch, 'card', $inv->total_minor, [$inv->id => $inv->total_minor], 'pay-issue-race-pay-'.uniqid());

                return 'paid';
            }
            app(BillingActions::class)->issueForSession(TableSession::query()->findOrFail($session->id));

            return 'invoiced';
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_pay_issue_sleep ON payments');
        DB::statement('DROP TRIGGER IF EXISTS dinevara_pay_issue_sleep_inv ON invoices');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_pay_issue_sleep()');
    }

    sort($results);
    expect($results)->toBe(['invoiced', 'paid'])
        ->and($shares[0]->fresh()->balance_minor_cache)->toBe(0)
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();
});

/**
 * QA round 6 P1 race: online-board cash collection vs POS cash
 * collection of the SAME invoice. Both now take the cash
 * session first, so they serialize: exactly one collects, the
 * other revalidates a settled balance — no deadlock, no double
 * collection, register expected cash exact.
 */
test('online board collection racing pos cash collection does not deadlock or double collect', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $manager = concurrencyManager($tenant, $branch);
    $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Counter']);
    $cashSession = app(CashActions::class)->openRegister($register, 100000, $manager);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'board-pos-race-'.uniqid(), null, null, 'online', 'takeaway', 'Guest', '+8801712345678', true);
    $invoice = app(BillingActions::class)->issueForOrder($order);

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_board_pos_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_board_pos_sleep ON payments');
    DB::statement('CREATE TRIGGER dinevara_board_pos_sleep BEFORE INSERT ON payments FOR EACH ROW EXECUTE FUNCTION dinevara_board_pos_sleep()');

    try {
        $results = runConcurrently(2, function (int $i) use ($tenant, $branch, $order, $invoice, $manager) {
            app(TenantContext::class)->set($tenant->fresh());
            app(TenantContext::class)->setMembership($manager->fresh());
            app(TenantContext::class)->setBranch($branch->fresh());
            if ($i === 0) {
                $board = new OnlineOrdersBoard;
                $board->collectCash($order->id);

                return str_contains($board->notice, 'Cash collected') ? 'collected' : 'nothing';
            }
            try {
                $inv = Invoice::query()->findOrFail($invoice->id);
                app(BillingActions::class)->recordPayment($branch, 'cash', $inv->total_minor, [$inv->id => $inv->total_minor], 'board-pos-race-pay-'.uniqid(), null, $inv->total_minor);

                return 'collected';
            } catch (ValidationException) {
                // Balance revalidated under lock after the board
                // won: allocation exceeds the settled balance.
                return 'nothing';
            }
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_board_pos_sleep ON payments');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_board_pos_sleep()');
    }

    sort($results);
    expect($results)->toBe(['collected', 'nothing'])
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0);
    $captured = (int) DB::table('payments')->where('cash_register_session_id', $cashSession->id)->where('status', 'captured')->sum('amount_minor');
    expect($captured)->toBe($invoice->total_minor)
        ->and($cashSession->fresh()->expectedCashMinor())->toBe(100000 + $invoice->total_minor);
});

/**
 * QA round 6 P1 race: online-board collection vs cash refund
 * on the same partially-paid invoice — cash-first on both
 * paths serializes them; outstanding and register totals stay
 * exact whichever lands first.
 */
test('online board collection racing cash refund does not deadlock', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $manager = concurrencyManager($tenant, $branch);
    $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Counter']);
    $cashSession = app(CashActions::class)->openRegister($register, 100000, $manager);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'board-refund-race-'.uniqid(), null, null, 'online', 'takeaway', 'Guest', '+8801712345678', true);
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForOrder($order);
    $half = intdiv($invoice->total_minor, 2);
    $payment = $billing->recordPayment($branch, 'cash', $half, [$invoice->id => $half], 'board-refund-race-pay-'.uniqid(), null, $half);
    $refund = $billing->requestRefund($manager, $payment, $invoice, $half, 'guest_complaint', (string) Str::uuid());
    $billing->approveRefund($refund, $manager);
    $outstanding = $invoice->total_minor - $half;

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_board_refund_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_board_refund_sleep ON payments');
    DB::statement('CREATE TRIGGER dinevara_board_refund_sleep BEFORE INSERT ON payments FOR EACH ROW EXECUTE FUNCTION dinevara_board_refund_sleep()');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_board_refund_sleep_r ON refunds');
    DB::statement("CREATE TRIGGER dinevara_board_refund_sleep_r BEFORE UPDATE OF status ON refunds FOR EACH ROW WHEN (NEW.status = 'paid') EXECUTE FUNCTION dinevara_board_refund_sleep()");

    try {
        $results = runConcurrently(2, function (int $i) use ($tenant, $branch, $order, $refund, $manager) {
            app(TenantContext::class)->set($tenant->fresh());
            app(TenantContext::class)->setMembership($manager->fresh());
            app(TenantContext::class)->setBranch($branch->fresh());
            if ($i === 0) {
                $board = new OnlineOrdersBoard;
                $board->collectCash($order->id);

                return str_contains($board->notice, 'Cash collected') ? 'collected' : 'nothing';
            }
            app(BillingActions::class)->payRefund($manager->fresh(), Refund::query()->findOrFail($refund->id));

            return 'refunded';
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_board_refund_sleep ON payments');
        DB::statement('DROP TRIGGER IF EXISTS dinevara_board_refund_sleep_r ON refunds');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_board_refund_sleep()');
    }

    sort($results);
    expect($results)->toBe(['collected', 'refunded'])
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0)
        ->and($invoice->fresh()->paid_minor_cache)->toBe($outstanding);
    // Register: opening + half collected − half refunded +
    // outstanding collected = opening + outstanding.
    expect($cashSession->fresh()->expectedCashMinor())->toBe(100000 + $outstanding);
});

/**
 * QA round 7 race: two concurrent collectCashForOrder retries
 * with the SAME idempotency key. Both pass the pre-transaction
 * existence check; the loser blocks on the cash-session lock
 * and must return the winner's collected amount — not 0 from
 * the settled balance — with exactly one payment and the
 * register total exact.
 */
test('concurrent same-key collect cash retries return original amount exactly once', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $manager = concurrencyManager($tenant, $branch);
    $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Counter']);
    $cashSession = app(CashActions::class)->openRegister($register, 100000, $manager);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'collect-retry-race-'.uniqid(), null, null, 'online', 'takeaway', 'Guest', '+8801712345678', true);
    $invoice = app(BillingActions::class)->issueForOrder($order);
    $key = 'online-cash:'.$order->id.':'.Str::uuid();

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_collect_retry_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_collect_retry_sleep ON payments');
    DB::statement('CREATE TRIGGER dinevara_collect_retry_sleep BEFORE INSERT ON payments FOR EACH ROW EXECUTE FUNCTION dinevara_collect_retry_sleep()');

    try {
        $results = runConcurrently(2, function () use ($tenant, $branch, $order, $manager, $key) {
            app(TenantContext::class)->set($tenant->fresh());
            app(TenantContext::class)->setMembership($manager->fresh());
            app(TenantContext::class)->setBranch($branch->fresh());
            $collected = app(BillingActions::class)->collectCashForOrder(
                $branch->fresh(),
                Order::query()->findOrFail($order->id),
                $manager->fresh(),
                $key,
            );

            return 'collected:'.$collected;
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_collect_retry_sleep ON payments');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_collect_retry_sleep()');
    }

    sort($results);
    expect($results)->toBe(['collected:'.$invoice->total_minor, 'collected:'.$invoice->total_minor])
        ->and(DB::table('payments')->where('idempotency_key', $key)->count())->toBe(1)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0)
        ->and($cashSession->fresh()->expectedCashMinor())->toBe(100000 + $invoice->total_minor);
});

/**
 * PR #44 corrective race: concurrent createRecipe for the same
 * product — the unique (tenant, product, variant) index admits
 * exactly one; the loser gets the domain ValidationException,
 * never a raw SQL error or a duplicate row.
 */
test('concurrent recipe create yields exactly one recipe', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $manager = concurrencyManager($tenant, $branch);

    DB::statement('CREATE OR REPLACE FUNCTION dinevara_recipe_create_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_recipe_create_sleep ON recipes');
    DB::statement('CREATE TRIGGER dinevara_recipe_create_sleep BEFORE INSERT ON recipes FOR EACH ROW EXECUTE FUNCTION dinevara_recipe_create_sleep()');

    try {
        $results = runConcurrently(2, function () use ($tenant, $kacchi, $manager) {
            app(TenantContext::class)->set($tenant->fresh());
            try {
                $recipe = app(RecipeActions::class)->createRecipe($manager->fresh(), $kacchi->fresh());

                return 'created:'.$recipe->id;
            } catch (ValidationException) {
                return 'rejected';
            }
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_recipe_create_sleep ON recipes');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_recipe_create_sleep()');
    }

    sort($results);
    expect($results[1])->toBe('rejected')
        ->and($results[0])->toStartWith('created:')
        ->and(Recipe::withoutTenantScope()->where('tenant_id', $tenant->id)->where('product_id', $kacchi->id)->count())->toBe(1);
});

/**
 * PR #44 corrective race: publish v2 concurrently with placing a
 * multi-line order for the same product. One-query snapshot
 * resolution pins ONE composition: every item carries v1 or
 * every item carries v2, never a mix.
 */
test('concurrent publish never mixes recipe versions inside one order', function () {
    [$tenant, $table, $kacchi] = concurrencyWorld();
    $branch = $table->branch;
    $manager = concurrencyManager($tenant, $branch);
    $actions = app(RecipeActions::class);
    $rice = $actions->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $recipe = $actions->createRecipe($manager, $kacchi);
    $v1 = $actions->publish($manager, $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 180_000]]));
    $v2draft = $actions->createDraft($manager, $recipe, [['ingredient_id' => $rice->id, 'quantity_milli' => 200_000]]);
    $key = 'recipe-publish-race-'.uniqid();

    // Amplify: slow order item inserts so the publish lands
    // mid-placement; per-line resolution would mix versions.
    DB::statement('CREATE OR REPLACE FUNCTION dinevara_order_item_sleep() RETURNS trigger AS $$ BEGIN PERFORM pg_sleep(0.2); RETURN NEW; END; $$ LANGUAGE plpgsql');
    DB::statement('DROP TRIGGER IF EXISTS dinevara_order_item_sleep ON order_items');
    DB::statement('CREATE TRIGGER dinevara_order_item_sleep BEFORE INSERT ON order_items FOR EACH ROW EXECUTE FUNCTION dinevara_order_item_sleep()');

    try {
        $results = runConcurrently(2, function ($i) use ($tenant, $branch, $kacchi, $manager, $v2draft, $key) {
            app(TenantContext::class)->set($tenant->fresh());
            if ($i === 0) {
                $order = app(PlaceOrder::class)->execute($branch->fresh(), [
                    ['product_id' => $kacchi->id, 'qty' => 1],
                    ['product_id' => $kacchi->id, 'qty' => 1],
                    ['product_id' => $kacchi->id, 'qty' => 1],
                ], $key);

                return 'order:'.$order->id;
            }
            usleep(150_000);
            app(RecipeActions::class)->publish($manager->fresh(), $v2draft->fresh());

            return 'published';
        });
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS dinevara_order_item_sleep ON order_items');
        DB::statement('DROP FUNCTION IF EXISTS dinevara_order_item_sleep()');
    }

    expect($results)->toContain('published');
    $order = Order::query()->where('idempotency_key', $key)->firstOrFail();
    $pinned = $order->items->pluck('recipe_version_id')->unique()->values()->all();
    expect($pinned)->toHaveCount(1)
        ->and($pinned[0])->toBeIn([$v1->id, $v2draft->id]);
});
