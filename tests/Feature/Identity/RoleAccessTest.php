<?php

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\User;
use Database\Seeders\FoundationSeeder;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
});

/**
 * Role click-through matrix (specification section 10): each role reaches
 * exactly its allowed staff surfaces.
 */
dataset('role surfaces', [
    'owner' => ['owner', ['settings', 'team', 'menu', 'pos', 'kitchen', 'billing', 'reports'], []],
    'manager' => ['manager', ['settings', 'team', 'menu', 'pos', 'kitchen', 'billing', 'reports'], []],
    'cashier' => ['cashier', ['menu', 'pos', 'billing'], ['settings', 'team', 'kitchen', 'reports']],
    'waiter' => ['waiter', ['menu', 'pos'], ['settings', 'team', 'kitchen', 'billing', 'reports']],
    'kitchen' => ['kitchen', ['menu', 'kitchen'], ['settings', 'team', 'pos', 'billing', 'reports']],
    'accountant' => ['accountant', ['billing', 'reports'], ['settings', 'team', 'menu', 'pos', 'kitchen']],
]);

test('each staff role reaches only its allowed surfaces', function (string $role, array $allowed, array $denied) {
    $user = User::where('email', "{$role}@dhaka-darbar.test")->first();

    foreach ($allowed as $surface) {
        $this->actingAs($user)->get(route("staff.{$surface}"))->assertOk();
    }

    foreach ($denied as $surface) {
        $this->actingAs($user)->get(route("staff.{$surface}"))->assertForbidden();
    }
})->with('role surfaces');

test('dashboard reports the acting role and its abilities', function () {
    $kitchen = User::where('email', 'kitchen@dhaka-darbar.test')->first();

    $this->actingAs($kitchen)->get(route('staff.dashboard'))
        ->assertOk()
        ->assertJsonPath('acting_role', 'kitchen')
        ->assertJsonPath('acting_branch', 'main')
        ->assertJsonFragment(['abilities' => ['inventory.counts.record', 'inventory.movements.record', 'inventory.view', 'kitchen.operate', 'kitchen.view', 'menu.86', 'menu.view']]);
});

test('branch-pinned staff cannot act on another branch', function () {
    $cashier = User::where('email', 'cashier@dhaka-darbar.test')->first();
    $banani = Branch::withoutTenantScope()
        ->where('slug', 'banani')->first();

    $this->actingAs($cashier)
        ->get(route('staff.branch-pos', $banani))
        ->assertForbidden();
});

test('all-branch staff can act on any branch of their tenant', function () {
    $manager = User::where('email', 'manager@dhaka-darbar.test')->first();
    $banani = Branch::withoutTenantScope()
        ->where('slug', 'banani')->first();

    $this->actingAs($manager)
        ->get(route('staff.branch-pos', $banani))
        ->assertOk()
        ->assertJsonPath('branch', 'banani');
});
