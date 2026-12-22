<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Livewire\OnlineOrder;
use App\Modules\Ordering\Livewire\OnlineOrdersBoard;
use App\Modules\Ordering\Livewire\OnlineTracking;
use App\Modules\Ordering\Models\DeliveryZone;
use App\Modules\Ordering\Models\Order;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\ScreenshotSeeder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * P2C-02: online pickup/delivery ordering — zones, fees, minimums,
 * auto-issued invoices, token tracking, staff cash collection.
 */
function onlineWorld(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    $branch = Branch::where('slug', 'main')->firstOrFail();
    $kacchi = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name_en', 'Mutton Kacchi Biryani')->firstOrFail();
    $zone = DeliveryZone::where('name_en', 'Dhanmondi')->firstOrFail();

    return [$tenant, $branch, $kacchi, $zone];
}

test('delivery orders enforce the zone minimum and carry the fee into the invoice', function () {
    [$tenant, $branch, $kacchi, $zone] = onlineWorld();

    // One kacchi (৳480) meets the ৳300 Dhanmondi minimum.
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'delivery', 'Guest', '+8801712345678', true, null, $zone, 'House 1, Dhanmondi');
    expect($order->delivery_fee_minor)->toBe(6000)
        ->and($order->tracking_token)->not->toBeNull();

    $invoice = app(BillingActions::class)->issueForOrder($order);
    $vatAdded = $invoice->vat_mode_snapshot === 'inclusive' ? 0 : $invoice->vat_minor;
    expect($invoice->delivery_fee_minor)->toBe(6000)
        ->and($invoice->total_minor)->toBe($invoice->subtotal_minor - $invoice->discount_minor + $invoice->service_charge_minor + $vatAdded + 6000);

    // Below minimum: a cheap item alone is rejected before any write.
    $cheap = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->orderBy('price_minor')->firstOrFail();
    expect(fn () => app(PlaceOrder::class)->execute($branch, [['product_id' => $cheap->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'delivery', 'Guest', '+8801712345678', true, null, $zone, 'House 1'))
        ->toThrow(ValidationException::class);
    expect(Order::query()->where('channel', 'online')->count())->toBe(1);
});

test('pickup orders have no fee and no zone requirement', function () {
    [$tenant, $branch, $kacchi] = onlineWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway', 'Guest', '+8801712345678');
    expect($order->delivery_fee_minor)->toBe(0)
        ->and($order->delivery_zone_id)->toBeNull();
});

test('a zone from another branch or tenant is refused', function () {
    [$tenant, $branch, $kacchi] = onlineWorld();
    $foreignZone = DeliveryZone::withoutTenantScope()->create([
        'tenant_id' => Tenant::where('slug', '!=', 'dhaka-darbar')->firstOrFail()->id,
        'branch_id' => Branch::withoutTenantScope()->where('tenant_id', '!=', $tenant->id)->firstOrFail()->id,
        'name_en' => 'Elsewhere', 'fee_minor' => 100, 'min_order_minor' => 0,
    ]);
    expect(fn () => app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'delivery', 'G', '+8801712345678', true, null, $foreignZone, 'Addr'))
        ->toThrow(ValidationException::class);
});

test('guest checkout through the online page places the order and issues the invoice', function () {
    [$tenant, $branch, $kacchi, $zone] = onlineWorld();

    Livewire::test(OnlineOrder::class, ['tenant' => 'dhaka-darbar'])
        ->set('cart', [['product_id' => $kacchi->id, 'qty' => 1, 'modifiers' => [], 'note' => '']])
        ->set('fulfilment', 'delivery')
        ->set('zoneId', $zone->id)
        ->set('addressText', 'House 9, Road 3, Dhanmondi')
        ->set('guestName', 'Farhana')
        ->set('guestPhone', '01712345678')
        ->call('placeOrder')
        ->assertRedirect();

    $order = Order::query()->where('channel', 'online')->firstOrFail();
    expect($order->guest_phone)->toBe('+8801712345678')
        ->and($order->type)->toBe('delivery')
        ->and($order->invoices()->exists())->toBeTrue()
        ->and($order->kitchenTickets()->exists())->toBeTrue();
});

test('checkout with an invalid phone or below-minimum cart does not place an order', function () {
    [$tenant, $branch, $kacchi, $zone] = onlineWorld();
    $cheap = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->orderBy('price_minor')->firstOrFail();

    Livewire::test(OnlineOrder::class, ['tenant' => 'dhaka-darbar'])
        ->set('cart', [['product_id' => $cheap->id, 'qty' => 1, 'modifiers' => [], 'note' => '']])
        ->set('fulfilment', 'delivery')
        ->set('zoneId', $zone->id)
        ->set('addressText', 'House 9')
        ->set('guestName', 'Farhana')
        ->set('guestPhone', '01712345678')
        ->call('placeOrder')
        ->assertSet('notice', fn ($n) => $n !== '');

    Livewire::test(OnlineOrder::class, ['tenant' => 'dhaka-darbar'])
        ->set('cart', [['product_id' => $kacchi->id, 'qty' => 1, 'modifiers' => [], 'note' => '']])
        ->set('guestName', 'Farhana')
        ->set('guestPhone', '123')
        ->call('placeOrder')
        ->assertSet('notice', fn ($n) => $n !== '');

    expect(Order::query()->where('channel', 'online')->count())->toBe(0);
});

test('tracking requires the order token and shows balance and timeline', function () {
    [$tenant, $branch, $kacchi, $zone] = onlineWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'delivery', 'Guest', '+8801712345678', true, null, $zone, 'House 1');
    app(BillingActions::class)->issueForOrder($order);

    Livewire::test(OnlineTracking::class, ['tenant' => 'dhaka-darbar', 'token' => $order->tracking_token])
        ->assertSee('#'.$order->id)
        ->assertSee('৳60.00');

    test()->get('/r/dhaka-darbar/order/'.Str::uuid())->assertNotFound();
    test()->get('/r/dhaka-darbar/order/'.$order->tracking_token)->assertOk();
});

test('staff collect cash and complete the handover from the online board', function () {
    [$tenant, $branch, $kacchi, $zone] = onlineWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'delivery', 'Guest', '+8801712345678', true, null, $zone, 'House 1');
    $invoice = app(BillingActions::class)->issueForOrder($order);

    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    test()->actingAs($owner);
    $membership = $owner->memberships()->where('tenant_id', $tenant->id)->firstOrFail();
    app(TenantContext::class)->set($tenant);
    app(TenantContext::class)->setMembership($membership);
    app(TenantContext::class)->setBranch($branch);

    // Completion is refused while the kitchen still holds items.
    Livewire::test(OnlineOrdersBoard::class)
        ->call('complete', $order->id)
        ->assertSet('notice', 'Order #'.$order->id.' still has items in the kitchen.');
    expect($order->fresh()->order_status)->not->toBe('completed');

    // Kitchen finishes every item, then cash + handover.
    $kitchen = app(KitchenActions::class);
    foreach ($order->kitchenTickets as $ticket) {
        foreach ($ticket->items as $item) {
            $kitchen->startItem($item);
            $kitchen->readyItem($item->fresh());
            $kitchen->serveItem($item->fresh());
        }
    }

    Livewire::test(OnlineOrdersBoard::class)
        ->call('collectCash', $order->id)
        ->call('complete', $order->id)
        // Repeating completion is a no-op, not a second handover.
        ->call('complete', $order->id)
        ->assertSet('notice', 'Order #'.$order->id.' is already completed.');

    expect($invoice->fresh()->balance_minor_cache)->toBe(0)
        ->and($order->fresh()->order_status)->toBe('completed')
        ->and($order->events()->where('event', 'completed')->count())->toBe(1);
});
