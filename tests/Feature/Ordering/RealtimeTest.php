<?php

use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Kitchen\Events\TicketUpdated;
use App\Modules\Kitchen\Livewire\KitchenDisplay;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Events\OrderPlaced;
use App\Modules\Ordering\Events\ServiceRequestChanged;
use App\Modules\Ordering\Models\ServiceRequest;
use App\Modules\Ordering\QrGuestBinding;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\ScreenshotSeeder;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

function realtimeSetup(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = seededTenant();
    $branch = Branch::withoutTenantScope()->where('tenant_id', $tenant->id)->where('slug', 'main')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    app(TenantContext::class)->setBranch($branch);

    return [$tenant, $branch];
}

test('placing an order broadcasts order.placed to the branch channel', function () {
    [$tenant, $branch] = realtimeSetup();
    Event::fake([OrderPlaced::class, TicketUpdated::class, ServiceRequestChanged::class]);

    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'rt-1');

    Event::assertDispatched(OrderPlaced::class, function (OrderPlaced $event) use ($tenant, $branch, $order) {
        $channels = array_map(fn ($c) => $c->name, $event->broadcastOn());

        return $event->order->id === $order->id
            && in_array("private-tenant.{$tenant->id}.branch.{$branch->id}", $channels, true)
            && $event->broadcastAs() === 'order.placed';
    });
});

test('kitchen progress and service requests broadcast updates', function () {
    [$tenant, $branch] = realtimeSetup();
    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'rt-2');
    $ticket = $order->kitchenTickets->first();

    Event::fake([TicketUpdated::class, ServiceRequestChanged::class]);
    app(KitchenActions::class)->startItem($ticket->items->first());
    Event::assertDispatched(TicketUpdated::class, fn (TicketUpdated $e) => $e->broadcastAs() === 'ticket.updated');

    $table = DiningTable::withoutTenantScope()->where('name', 'T1')->orderBy('id')->firstOrFail();
    $session = app(TableSessionActions::class)->open($table, 2, null, 'staff');
    ServiceRequest::openFor($session, 'waiter');
    Event::assertDispatched(ServiceRequestChanged::class, fn (ServiceRequestChanged $e) => $e->broadcastAs() === 'service.request');
});

test('staff channel auth allows own branch and denies other tenants', function () {
    [$tenant, $branch] = realtimeSetup();
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => '12345']);
    // Channels register on the default broadcaster at boot (null in
    // tests); re-register them on the reverb connection under test.
    require base_path('routes/channels.php');

    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();

    $this->actingAs($owner)
        ->post('/broadcasting/auth', ['channel_name' => "private-tenant.{$tenant->id}.branch.{$branch->id}", 'socket_id' => '123.456'])
        ->assertOk();

    $this->actingAs($owner)
        ->post('/broadcasting/auth', ['channel_name' => 'private-tenant.999.branch.1', 'socket_id' => '123.456'])
        ->assertForbidden();
});

test('guest channel auth requires the verified qr table session', function () {
    [$tenant, $branch] = realtimeSetup();
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => '12345']);
    // Channels register on the default broadcaster at boot (null in
    // tests); re-register them on the reverb connection under test.
    require base_path('routes/channels.php');

    $table = DiningTable::withoutTenantScope()->where('name', 'T1')->orderBy('id')->firstOrFail();
    $session = app(TableSessionActions::class)->open($table, 2, null, 'qr');

    $this->post('/broadcasting/auth', ['channel_name' => "private-qr-session.{$session->id}", 'socket_id' => '123.456'])
        ->assertForbidden();

    // A binding without a dining session is not enough: the guest
    // must be bound to this session under the current token
    // generation.
    session([QrGuestBinding::key($tenant->id) => [
        'table_id' => $table->id,
        'token_hash' => (string) $table->qr_token_hash,
        'session_id' => null,
        'scan_max_session_id' => $session->id,
    ]]);
    $this->post('/broadcasting/auth', ['channel_name' => "private-qr-session.{$session->id}", 'socket_id' => '123.456'])
        ->assertForbidden();

    // Scanning while the session is active binds the guest to it
    // immediately, before any order.
    QrGuestBinding::bind($tenant, $table);
    expect(QrGuestBinding::get($tenant->id)['session_id'])->toBe($session->id);
    $this->post('/broadcasting/auth', ['channel_name' => "private-qr-session.{$session->id}", 'socket_id' => '123.456'])
        ->assertOk();
});

test('polling fallback keeps kds and tracking working without realtime', function () {
    [$tenant, $branch] = realtimeSetup();
    config(['broadcasting.default' => 'null']);

    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    $this->actingAs($owner);
    app(TenantContext::class)->setMembership(TenantMembership::withoutTenantScope()
        ->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->firstOrFail());

    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();

    $component = Livewire::test(KitchenDisplay::class);
    app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'rt-3');

    // Poll cycle notices the new ticket and the board renders it.
    expect($component->call('checkNewTickets')->get('lastTicketId'))->toBeGreaterThan(0);
    $component->assertSee('মাটন কাচ্চি বিরিয়ানি')->assertSee('Polling live');
});
