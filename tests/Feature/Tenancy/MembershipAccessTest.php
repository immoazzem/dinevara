<?php

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;

test('a member can reach the tenant dashboard and sees only own branches', function () {
    $tenant = Tenant::factory()->create(['slug' => 'dhaka-darbar']);
    $other = Tenant::factory()->create(['slug' => 'other-tenant']);
    $owner = User::factory()->create();

    TenantMembership::withoutTenantScope()->create([
        'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'role' => 'owner', 'status' => 'active',
    ]);
    Branch::withoutTenantScope()->create(['tenant_id' => $tenant->id, 'name' => 'Main', 'slug' => 'main']);
    Branch::withoutTenantScope()->create(['tenant_id' => $other->id, 'name' => 'Secret', 'slug' => 'secret']);

    $this->actingAs($owner)
        ->withHeader('X-Tenant-Slug', 'dhaka-darbar')
        ->getJson('/tenant/dashboard')
        ->assertOk()
        ->assertJsonPath('tenant', 'dhaka-darbar')
        ->assertJsonPath('branches', ['main']);
});

test('a non-member is blocked from another tenant', function () {
    $tenant = Tenant::factory()->create(['slug' => 'dhaka-darbar']);
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->withHeader('X-Tenant-Slug', 'dhaka-darbar')
        ->getJson('/tenant/dashboard')
        ->assertForbidden();
});

test('a suspended membership does not grant access', function () {
    $tenant = Tenant::factory()->create(['slug' => 'dhaka-darbar']);
    $user = User::factory()->create();

    TenantMembership::withoutTenantScope()->create([
        'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => 'cashier', 'status' => 'suspended',
    ]);

    $this->actingAs($user)
        ->withHeader('X-Tenant-Slug', 'dhaka-darbar')
        ->getJson('/tenant/dashboard')
        ->assertForbidden();
});
