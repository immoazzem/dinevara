<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Livewire\QrMenu;
use App\Modules\Ordering\Livewire\QrTracking;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\ServiceRequest;
use App\Modules\Ordering\QrGuestBinding;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\ScreenshotSeeder;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 2B corrective pass: guest authorization is bound to one
 * dining session under one QR token generation, revalidated on
 * every action, and revoked by rotation, closure, transfer, merge.
 */
function qrSecurityWorld(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    $table = DiningTable::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name', 'T1')->orderBy('id')->firstOrFail();
    $kacchi = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();

    return [$tenant, $table, $kacchi];
}

function guestOrder(Tenant $tenant, DiningTable $table, Product $product): Order
{
    QrGuestBinding::bind($tenant, $table);
    Livewire::test(QrMenu::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id])
        ->call('selectProduct', $product->id)
        ->call('addToCart')
        ->call('submitOrder')
        ->assertRedirect();

    return Order::query()->where('channel', 'qr')->latest('id')->firstOrFail();
}

test('token rotation revokes the guest binding immediately', function () {
    [$tenant, $table, $kacchi] = qrSecurityWorld();
    $order = guestOrder($tenant, $table, $kacchi);

    Livewire::test(QrTracking::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id, 'order' => $order->id])
        ->assertOk();

    $table->generateQrToken();

    Livewire::test(QrTracking::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id, 'order' => $order->id])
        ->assertForbidden();
    expect(QrGuestBinding::get($tenant->id))->toBeNull()
        ->and(QrGuestBinding::authorizesSession($tenant->id, $order->table_session_id))->toBeFalse();
});

test('session closure revokes actions and channel, and the next session stays invisible', function () {
    [$tenant, $table, $kacchi] = qrSecurityWorld();
    $order = guestOrder($tenant, $table, $kacchi);
    $session = $order->tableSession;

    $component = Livewire::test(QrTracking::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id, 'order' => $order->id])
        ->assertOk();

    // Settle and close the session as staff would.
    app(BillingActions::class)->issueForSession($session->fresh());
    $invoice = $session->fresh()->invoices->first();
    app(BillingActions::class)->recordPayment($session->branch, 'cash', $invoice->total_minor, [$invoice->id => $invoice->total_minor], (string) Str::uuid(), null, 100000);
    $order->kitchenTickets->each(fn ($t) => $t->items->each(fn ($i) => app(KitchenActions::class)->serveItem(app(KitchenActions::class)->readyItem($i))));
    app(TableSessionActions::class)->close($session->fresh(), null);

    // Actions are revoked; the channel is revoked.
    $component->call('callWaiter')->assertForbidden();
    expect(QrGuestBinding::authorizesSession($tenant->id, $session->id))->toBeFalse();

    // A subsequent session on the same table is never visible to the
    // previous guest: tracking still binds the closed session only.
    $next = app(TableSessionActions::class)->open($table->fresh(), 2, null, 'staff');
    app(PlaceOrder::class)->execute($table->branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), $next, null, 'pos');

    Livewire::test(QrTracking::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id, 'order' => $order->id])
        ->assertOk()
        ->assertDontSee('Order #'.$next->orders->first()->id);

    // The previous guest cannot open the new session's tracking.
    Livewire::test(QrTracking::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id, 'order' => $next->orders->first()->id])
        ->assertForbidden();
});

test('transfer revokes the guest binding for the moved session', function () {
    [$tenant, $table, $kacchi] = qrSecurityWorld();
    $order = guestOrder($tenant, $table, $kacchi);
    $session = $order->tableSession;

    $target = DiningTable::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name', 'T2')->orderBy('id')->firstOrFail();
    app(TableSessionActions::class)->transfer($session, $target, null);

    Livewire::test(QrTracking::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id, 'order' => $order->id])
        ->assertForbidden();
    expect(QrGuestBinding::authorizesSession($tenant->id, $session->id))->toBeFalse()
        ->and($order->fresh()->table_session_id)->toBe($session->id);
});

test('merge revokes source guests and preserves orders, tickets and billing on the target', function () {
    [$tenant, $table, $kacchi] = qrSecurityWorld();
    $order = guestOrder($tenant, $table, $kacchi);
    $source = $order->tableSession;

    $t2 = DiningTable::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name', 'T2')->orderBy('id')->firstOrFail();
    $target = app(TableSessionActions::class)->open($t2, 3, null, 'staff');
    $targetOrder = app(PlaceOrder::class)->execute($t2->branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), $target, null, 'pos');

    app(TableSessionActions::class)->merge($source, $target, null);

    // Orders and their kitchen tickets now belong to the target.
    expect($order->fresh()->table_session_id)->toBe($target->id)
        ->and($order->fresh()->kitchenTickets->first()->table_session_id)->toBe($target->id)
        ->and($source->fresh()->wasMergedOut())->toBeTrue();

    // Billing for the merged session covers both orders.
    $invoice = app(BillingActions::class)->issueForSession($target->fresh());
    expect($invoice->lines()->count())->toBeGreaterThanOrEqual(2);

    // Source guests are revoked.
    Livewire::test(QrTracking::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id, 'order' => $order->id])
        ->assertForbidden();
    expect(QrGuestBinding::authorizesSession($tenant->id, $source->id))->toBeFalse();
});

test('tampered livewire identifiers cannot reach another tenant, table or order', function () {
    [$tenant, $table, $kacchi] = qrSecurityWorld();
    $order = guestOrder($tenant, $table, $kacchi);

    $component = Livewire::test(QrTracking::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id, 'order' => $order->id]);

    // Locked properties reject client modification outright.
    foreach (['orderId', 'sessionId', 'tableId', 'tenantId'] as $prop) {
        expect(fn () => $component->set($prop, 999999))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    }

    // Menu identifiers are locked the same way.
    $menu = Livewire::test(QrMenu::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id]);
    foreach (['tableId', 'tenantId'] as $prop) {
        expect(fn () => $menu->set($prop, 999999))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    }
});

test('a retry after a lost response reuses the client-held uuid and never duplicates', function () {
    [$tenant, $table, $kacchi] = qrSecurityWorld();
    QrGuestBinding::bind($tenant, $table);

    $browser = Livewire::test(QrMenu::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id]);
    // The UUID bound to this logical client request, held by the
    // browser in its component state before submission.
    $clientUuid = $browser->get('submissionUuid');
    expect(Str::isUuid($clientUuid))->toBeTrue();

    $browser->call('selectProduct', $kacchi->id)
        ->call('addToCart')
        ->call('submitOrder')
        ->assertRedirect();

    $first = Order::query()->where('channel', 'qr')->latest('id')->firstOrFail();
    expect($first->idempotency_key)->toBe($clientUuid);

    // The server committed, but the response never reached the
    // browser: it never received the rotated UUID, so its
    // component state still carries the original one. The retry
    // is the same browser state submitting again — no server
    // session state is touched or reset.
    $retry = Livewire::test(QrMenu::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id])
        ->set('submissionUuid', $clientUuid)
        ->call('selectProduct', $kacchi->id)
        ->call('addToCart')
        ->call('submitOrder')
        ->assertRedirect();

    expect(Order::query()->where('channel', 'qr')->count())->toBe(1)
        ->and(Order::query()->where('channel', 'qr')->latest('id')->firstOrFail()->id)->toBe($first->id);
});

test('an intentional identical repeat order creates a second order', function () {
    [$tenant, $table, $kacchi] = qrSecurityWorld();
    QrGuestBinding::bind($tenant, $table);

    $browser = Livewire::test(QrMenu::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id]);
    $firstUuid = $browser->get('submissionUuid');

    $browser->call('selectProduct', $kacchi->id)
        ->call('addToCart')
        ->call('submitOrder')
        ->assertRedirect();

    // The browser received the success response, including the
    // rotated UUID for its next logical order.
    expect($browser->get('submissionUuid'))->not->toBe($firstUuid);

    // The guest deliberately orders the same dish again.
    $browser->call('selectProduct', $kacchi->id)
        ->call('addToCart')
        ->call('submitOrder')
        ->assertRedirect();

    $orders = Order::query()->where('channel', 'qr')->orderBy('id')->get();
    expect($orders)->toHaveCount(2)
        ->and($orders[0]->idempotency_key)->toBe($firstUuid)
        ->and($orders[1]->idempotency_key)->not->toBe($firstUuid)
        ->and($orders[0]->table_session_id)->toBe($orders[1]->table_session_id);
});

test('simultaneous submissions with the same uuid produce one order and one ticket set', function () {
    [$tenant, $table, $kacchi] = qrSecurityWorld();
    QrGuestBinding::bind($tenant, $table);

    $sharedUuid = (string) Str::uuid();
    $submit = fn () => Livewire::test(QrMenu::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id])
        ->set('submissionUuid', $sharedUuid)
        ->call('selectProduct', $kacchi->id)
        ->call('addToCart')
        ->call('submitOrder');

    // Two in-flight submissions of the same logical request
    // (double tap / two tabs racing): both carry the same UUID.
    $submit()->assertRedirect();
    $submit()->assertRedirect();

    $orders = Order::query()->where('channel', 'qr')->get();
    expect($orders)->toHaveCount(1);

    $order = $orders->first();
    expect($order->kitchenTickets)->toHaveCount(1)
        ->and($order->kitchenTickets->first()->items)->toHaveCount(1);
});

test('guest binds to the active session at scan time, before any order', function () {
    [$tenant, $table] = qrSecurityWorld();
    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');

    QrGuestBinding::bind($tenant, $table);

    $binding = QrGuestBinding::get($tenant->id);
    expect($binding['session_id'])->toBe($session->id)
        ->and(QrGuestBinding::authorizesSession($tenant->id, $session->id))->toBeTrue()
        ->and(Order::query()->where('channel', 'qr')->count())->toBe(0);
});

test('a browser scanned before any session binds to the first session staff open', function () {
    [$tenant, $table] = qrSecurityWorld();

    QrGuestBinding::bind($tenant, $table);
    expect(QrGuestBinding::get($tenant->id)['session_id'])->toBeNull();

    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');
    $bound = QrGuestBinding::validate($tenant, $table, true);

    expect($bound?->id)->toBe($session->id)
        ->and(QrGuestBinding::get($tenant->id)['session_id'])->toBe($session->id);
});

test('a previously scanned browser cannot silently inherit a subsequent session', function () {
    [$tenant, $table] = qrSecurityWorld();

    // Scan while no session exists; a session opens and ends
    // before the guest acts; a new session opens afterwards.
    QrGuestBinding::bind($tenant, $table);
    $first = app(TableSessionActions::class)->open($table, 2, null, 'staff');
    app(TableSessionActions::class)->close($first, null);
    $second = app(TableSessionActions::class)->open($table, 2, null, 'staff');

    expect(fn () => QrGuestBinding::validate($tenant, $table, true))
        ->toThrow(HttpException::class)
        ->and(QrGuestBinding::get($tenant->id))->toBeNull()
        ->and(QrGuestBinding::authorizesSession($tenant->id, $second->id))->toBeFalse();
});

test('duplicate service requests collapse to one open row', function () {
    [$tenant, $table, $kacchi] = qrSecurityWorld();
    $order = guestOrder($tenant, $table, $kacchi);
    $session = $order->tableSession;

    $a = ServiceRequest::openFor($session, 'waiter');
    $b = ServiceRequest::openFor($session, 'waiter');

    expect($a->id)->toBe($b->id)
        ->and(ServiceRequest::where('table_session_id', $session->id)->where('type', 'waiter')->whereIn('status', ['open', 'acknowledged'])->count())->toBe(1);
});
