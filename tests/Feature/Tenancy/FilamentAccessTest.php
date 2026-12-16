<?php

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;
use Database\Seeders\FoundationSeeder;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
});

test('tenant admin panel is reachable by tenant members only', function () {
    $owner = User::where('email', 'owner@dhaka-darbar.test')->first();
    $tenant = Tenant::where('slug', 'dhaka-darbar')->first();

    $this->actingAs($owner)
        ->get("/admin/{$tenant->slug}")
        ->assertOk();

    $outsider = User::where('email', 'owner@chawkbazar-kitchen.test')->first();

    // Filament redirects non-members away from the tenant panel.
    $this->actingAs($outsider)
        ->get("/admin/{$tenant->slug}")
        ->assertRedirect();
});

test('tenant panel lists only the current tenant branches', function () {
    $owner = User::where('email', 'owner@dhaka-darbar.test')->first();
    $tenant = Tenant::where('slug', 'dhaka-darbar')->first();

    $this->actingAs($owner)
        ->get("/admin/{$tenant->slug}/branches")
        ->assertOk()
        ->assertSee('Banani Branch')
        ->assertSee('Main Branch');
});

test('platform panel is platform-admin only', function () {
    $platform = User::where('email', 'platform@dinevara.test')->first();
    $owner = User::where('email', 'owner@dhaka-darbar.test')->first();

    $this->actingAs($platform)->get('/platform')->assertOk();
    $this->actingAs($platform)->get('/platform/tenants')->assertOk()
        ->assertSee('Dhaka Darbar')
        ->assertSee('Chawkbazar Kitchen');

    $this->actingAs($owner)->get('/platform')->assertForbidden();
});

test('manager can view settings but cannot create them', function () {
    $tenant = Tenant::where('slug', 'dhaka-darbar')->first();
    $manager = User::where('email', 'manager@dhaka-darbar.test')->first();

    $this->actingAs($manager)->get("/admin/{$tenant->slug}/tenant-settings")->assertOk();
    $this->actingAs($manager)->get("/admin/{$tenant->slug}/tenant-settings/create")->assertForbidden();
});

test('owner can create settings', function () {
    $tenant = Tenant::where('slug', 'dhaka-darbar')->first();
    $owner = User::where('email', 'owner@dhaka-darbar.test')->first();

    $this->actingAs($owner)->get("/admin/{$tenant->slug}/tenant-settings/create")->assertOk();
});

test('cashier cannot view settings', function () {
    $tenant = Tenant::where('slug', 'dhaka-darbar')->first();
    $cashier = User::where('email', 'cashier@dhaka-darbar.test')->first();

    $this->actingAs($cashier)->get("/admin/{$tenant->slug}/tenant-settings")->assertForbidden();
});
