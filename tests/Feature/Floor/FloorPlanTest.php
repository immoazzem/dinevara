<?php

use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Livewire\FloorPlan;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Models\ServiceRequest;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\ScreenshotSeeder;
use Livewire\Livewire;

function floorSetup(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = seededTenant();
    $branch = Branch::withoutTenantScope()->where('tenant_id', $tenant->id)->where('slug', 'main')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    app(TenantContext::class)->setBranch($branch);
    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    test()->actingAs($owner);
    app(TenantContext::class)->setMembership(TenantMembership::withoutTenantScope()
        ->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->firstOrFail());

    return [$tenant, $branch];
}

test('floor plan shows tables with states and zones', function () {
    [$tenant] = floorSetup();
    $t1 = DiningTable::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name', 'T1')->orderBy('id')->firstOrFail();
    app(TableSessionActions::class)->open($t1, 3, null, 'staff');

    Livewire::test(FloorPlan::class)
        ->assertSee('Floor plan')
        ->assertSee('Main hall')
        ->assertSee('Occupied')
        ->assertSee('Free')
        ->call('setZone', 'Window')
        ->assertDontSee('T1');
});

test('session actions run from the plan: open, bill, transfer, close', function () {
    [$tenant, $branch] = floorSetup();
    $t2 = DiningTable::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name', 'T2')->orderBy('id')->firstOrFail();
    $t3 = DiningTable::withoutTenantScope()->where('branch_id', $branch->id)->get()
        ->first(fn (DiningTable $t) => $t->id !== $t2->id && $t->activeSession() === null);

    $component = Livewire::test(FloorPlan::class)
        ->call('selectTable', $t2->id)
        ->set('guestCount', 4)
        ->call('openSession')
        ->assertSee('Table opened.');

    $session = $t2->fresh()->activeSession();
    expect($session)->not->toBeNull()->and($session->guest_count)->toBe(4);

    $component->call('requestBill')->assertSee('Bill requested.');
    expect($session->fresh()->status)->toBe('bill_requested')
        ->and(ServiceRequest::withoutTenantScope()->where('type', 'bill')->count())->toBe(1);

    $component->set('transferToId', $t3->id)->call('transferSession')->assertSee('Session transferred.');
    expect($session->fresh()->table_id)->toBe($t3->id)
        ->and($t2->fresh()->activeSession())->toBeNull();

    // No orders and no invoices: close succeeds.
    $component->call('closeSession')->assertSee('Table closed.');
    expect($session->fresh()->status)->toBe('closed');
});

test('waiter calls surface on the plan and can be handled', function () {
    [$tenant, $branch] = floorSetup();
    $t1 = DiningTable::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name', 'T1')->orderBy('id')->firstOrFail();
    $session = app(TableSessionActions::class)->open($t1, 2, null, 'qr');
    $request = ServiceRequest::openFor($session, 'waiter');

    $component = Livewire::test(FloorPlan::class)
        ->assertSee('🔔')
        ->call('selectTable', $t1->id)
        ->assertSee('Waiter called')
        ->call('acknowledgeRequest', $request->id);

    expect($request->fresh()->status)->toBe('acknowledged');

    $component->call('completeRequest', $request->id);
    expect($request->fresh()->status)->toBe('done')
        ->and($request->fresh()->completed_at)->not->toBeNull();
});

test('close is refused while kitchen fulfilment is incomplete', function () {
    [$tenant, $branch] = floorSetup();
    $t1 = DiningTable::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name', 'T1')->orderBy('id')->firstOrFail();
    $session = app(TableSessionActions::class)->open($t1, 2, null, 'staff');
    $kacchi = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();
    app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'floor-1', $session);

    Livewire::test(FloorPlan::class)
        ->call('selectTable', $t1->id)
        ->call('closeSession')
        ->assertSee('Kitchen fulfilment is not complete');

    expect($session->fresh()->status)->toBe('open');
});
