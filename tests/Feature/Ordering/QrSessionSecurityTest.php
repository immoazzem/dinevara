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

test('resubmitting the same cart reuses the submission key and never duplicates', function () {
    [$tenant, $table, $kacchi] = qrSecurityWorld();
    QrGuestBinding::bind($tenant, $table);

    $component = Livewire::test(QrMenu::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id])
        ->call('selectProduct', $kacchi->id)
        ->call('addToCart')
        ->call('submitOrder')
        ->assertRedirect();

    $first = Order::query()->where('channel', 'qr')->latest('id')->firstOrFail();
    $stored = session('qr_submit:'.$table->id);
    expect($stored['key'])->toBe($first->idempotency_key);

    // A retry of the identical cart (lost response) reuses the key.
    $component->call('selectProduct', $kacchi->id)->call('addToCart')->call('submitOrder');

    expect(Order::query()->where('channel', 'qr')->count())->toBe(1);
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
