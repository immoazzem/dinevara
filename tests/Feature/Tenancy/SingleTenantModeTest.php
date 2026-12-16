<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\Livewire\TenantSwitcher;
use Database\Seeders\FoundationSeeder;
use Livewire\Livewire;

beforeEach(function () {
    // Config mutations from earlier tests in the same worker process must
    // not leak: always start from multi-tenant defaults.
    config(['tenancy.mode' => 'multi', 'tenancy.single_tenant_slug' => null]);
    session()->flush();

    $this->seed(FoundationSeeder::class);
});

test('single-tenant mode pins the configured tenant', function () {
    config(['tenancy.mode' => 'single', 'tenancy.single_tenant_slug' => 'chawkbazar-kitchen']);

    $owner = User::where('email', 'owner@chawkbazar-kitchen.test')->first();

    // Even with a conflicting header, resolution stays on the configured tenant.
    $this->actingAs($owner)
        ->withHeader('X-Tenant-Slug', 'dhaka-darbar')
        ->get(route('staff.dashboard'))
        ->assertOk()
        ->assertJsonPath('tenant', 'chawkbazar-kitchen');
});

test('single-tenant mode rejects members of other tenants', function () {
    config(['tenancy.mode' => 'single', 'tenancy.single_tenant_slug' => 'chawkbazar-kitchen']);

    $otherOwner = User::where('email', 'owner@dhaka-darbar.test')->first();

    $this->actingAs($otherOwner)
        ->get(route('staff.dashboard'))
        ->assertForbidden();
});

test('single-tenant mode disables tenant switching and platform panel', function () {
    config(['tenancy.mode' => 'single', 'tenancy.single_tenant_slug' => 'dhaka-darbar']);

    $owner = User::where('email', 'owner@dhaka-darbar.test')->first();
    $platform = User::where('email', 'platform@dinevara.test')->first();

    $this->actingAs($owner);
    Livewire::test(TenantSwitcher::class)
        ->call('switchTo', 2)
        ->assertForbidden();

    expect($platform->canAccessPanel(app('filament')->getPanel('platform')))->toBeFalse();
});

test('multi-tenant mode allows switching between member tenants', function () {
    $owner = User::where('email', 'owner@dhaka-darbar.test')->first();
    $chawkbazar = Tenant::where('slug', 'chawkbazar-kitchen')->first();

    // Give the owner a membership in the second tenant too.
    TenantMembership::withoutTenantScope()->create([
        'tenant_id' => $chawkbazar->id,
        'user_id' => $owner->id,
        'role' => 'manager',
        'status' => 'active',
    ]);

    $this->actingAs($owner);
    $this->get(route('staff.dashboard'))->assertJsonPath('tenant', 'dhaka-darbar');

    Livewire::test(TenantSwitcher::class)->call('switchTo', $chawkbazar->id);

    $this->get(route('staff.dashboard'))
        ->assertOk()
        ->assertJsonPath('tenant', 'chawkbazar-kitchen')
        ->assertJsonPath('acting_role', 'manager')
        ->assertJsonPath('branches', ['main']);
});

test('tenant switching keeps foundation data isolated', function () {
    $owner = User::where('email', 'owner@dhaka-darbar.test')->first();

    $response = $this->actingAs($owner)->get(route('staff.dashboard'))->assertOk();
    expect(collect($response->json('branches'))->sort()->values()->all())->toBe(['banani', 'main']);

    // The other tenant's owner sees only their own branch.
    $other = User::where('email', 'owner@chawkbazar-kitchen.test')->first();
    $this->actingAs($other)->get(route('staff.dashboard'))
        ->assertOk()
        ->assertJsonPath('branches', ['main']);
});
