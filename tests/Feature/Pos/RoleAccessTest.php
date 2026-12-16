<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;

beforeEach(function () {
    // Staff pages render the Vite-built layout; role checks must not
    // depend on a frontend build existing in the test environment.
    $this->withoutVite();
});

function roleUser(string $role): User
{
    $tenant = Tenant::factory()->create();
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    $user = User::create(['name' => ucfirst($role), 'email' => $role.'@test.local', 'password' => 'password']);
    $membership = TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'role' => $role,
        'status' => 'active',
        'branch_id' => $branch->id,
    ]);
    app(TenantContext::class)->set($tenant);
    app(TenantContext::class)->setMembership($membership);
    app(TenantContext::class)->setBranch($branch);
    session(['tenant_id' => $tenant->id, 'acting_membership_id' => $membership->id]);

    return $user;
}

test('kitchen role reaches the kitchen display but not the POS', function () {
    $kitchen = roleUser('kitchen');

    $this->actingAs($kitchen)->get(route('staff.kitchen.display'))->assertOk();
    $this->actingAs($kitchen)->get(route('staff.pos.screen'))->assertForbidden();
});

test('cashier reaches the POS but not the kitchen display', function () {
    $cashier = roleUser('cashier');

    $this->actingAs($cashier)->get(route('staff.pos.screen'))->assertOk();
    $this->actingAs($cashier)->get(route('staff.kitchen.display'))->assertForbidden();
});

test('waiter can place orders but cannot take billing actions', function () {
    $waiter = roleUser('waiter');

    expect($waiter->can('order.place'))->toBeTrue()
        ->and($waiter->can('billing.charge'))->toBeFalse()
        ->and($waiter->can('menu.86'))->toBeFalse();
});

test('accountant sees billing and reports but cannot charge', function () {
    $accountant = roleUser('accountant');

    expect($accountant->can('billing.view'))->toBeTrue()
        ->and($accountant->can('reports.view'))->toBeTrue()
        ->and($accountant->can('billing.charge'))->toBeFalse();
});
