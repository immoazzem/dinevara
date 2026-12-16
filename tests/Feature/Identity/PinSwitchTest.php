<?php

use App\Modules\Identity\Livewire\PinSwitch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Support\Models\DomainEventOutbox;
use Database\Seeders\FoundationSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
});

test('PIN switch changes the acting membership on a shared terminal', function () {
    $device = User::where('email', 'owner@dhaka-darbar.test')->first();
    $cashierMembership = TenantMembership::withoutTenantScope()
        ->whereHas('user', fn ($q) => $q->where('email', 'cashier@dhaka-darbar.test'))
        ->first();

    $this->actingAs($device);
    $this->get(route('staff.dashboard'))->assertJsonPath('acting_role', 'owner');

    Livewire::test(PinSwitch::class)
        ->set('membershipId', $cashierMembership->id)
        ->set('pin', '1003')
        ->call('switch')
        ->assertRedirect(route('staff.dashboard'));

    $this->get(route('staff.dashboard'))
        ->assertOk()
        ->assertJsonPath('acting_role', 'cashier');

    // The cashier role now governs access: reports are denied.
    $this->get(route('staff.reports'))->assertForbidden();
    $this->get(route('staff.pos'))->assertOk();
});

test('wrong PIN is rejected and the acting membership is unchanged', function () {
    $device = User::where('email', 'owner@dhaka-darbar.test')->first();
    $cashierMembership = TenantMembership::withoutTenantScope()
        ->whereHas('user', fn ($q) => $q->where('email', 'cashier@dhaka-darbar.test'))
        ->first();

    $this->actingAs($device);

    Livewire::test(PinSwitch::class)
        ->set('membershipId', $cashierMembership->id)
        ->set('pin', '9999')
        ->call('switch')
        ->assertHasErrors('pin');

    $this->get(route('staff.dashboard'))->assertJsonPath('acting_role', 'owner');
});

test('PIN switch writes an audit outbox event', function () {
    $device = User::where('email', 'owner@dhaka-darbar.test')->first();
    $waiterMembership = TenantMembership::withoutTenantScope()
        ->whereHas('user', fn ($q) => $q->where('email', 'waiter@dhaka-darbar.test'))
        ->first();

    $this->actingAs($device);

    Livewire::test(PinSwitch::class)
        ->set('membershipId', $waiterMembership->id)
        ->set('pin', '1004')
        ->call('switch');

    $event = DomainEventOutbox::query()->where('event_type', 'identity.pin_switch')->first();

    expect($event)->not->toBeNull()
        ->and($event->payload['membership_id'])->toBe($waiterMembership->id)
        ->and($event->payload['role'])->toBe('waiter');
});
