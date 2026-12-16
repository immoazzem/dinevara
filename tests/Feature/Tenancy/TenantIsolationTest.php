<?php

use App\Modules\Floor\Models\Branch;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;

test('branches are isolated per tenant even with overlapping slugs', function () {
    $tenantA = Tenant::factory()->create(['slug' => 'tenant-a']);
    $tenantB = Tenant::factory()->create(['slug' => 'tenant-b']);

    Branch::withoutTenantScope()->create([
        'tenant_id' => $tenantA->id, 'name' => 'Main A', 'slug' => 'main',
    ]);
    Branch::withoutTenantScope()->create([
        'tenant_id' => $tenantB->id, 'name' => 'Main B', 'slug' => 'main',
    ]);

    app(TenantContext::class)->set($tenantA);

    $branches = Branch::query()->get();

    expect($branches)->toHaveCount(1)
        ->and($branches->first()->name)->toBe('Main A')
        ->and($branches->first()->tenant_id)->toBe($tenantA->id);
});

test('new records inherit the resolved tenant id', function () {
    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);

    $branch = Branch::create(['name' => 'Uttara', 'slug' => 'uttara']);

    expect($branch->tenant_id)->toBe($tenant->id);
});

test('cross-tenant access requires the explicit withoutTenantScope opt-out', function () {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();

    Branch::withoutTenantScope()->create(['tenant_id' => $tenantA->id, 'name' => 'A', 'slug' => 'main']);
    Branch::withoutTenantScope()->create(['tenant_id' => $tenantB->id, 'name' => 'B', 'slug' => 'main']);

    app(TenantContext::class)->set($tenantA);

    expect(Branch::query()->count())->toBe(1)
        ->and(Branch::withoutTenantScope()->count())->toBe(2);
});
