<?php

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;
use Database\Seeders\ScreenshotSeeder;

test('filament menu admin lists products on the tenant-aware route', function () {
    $this->seed(ScreenshotSeeder::class);
    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();

    $this->actingAs($owner)
        ->get("/admin/{$tenant->slug}/products")
        ->assertOk()
        ->assertSee('Mutton Kacchi Biryani');

    $this->actingAs($owner)
        ->get("/admin/{$tenant->slug}/table-sessions")
        ->assertOk();
});

test('tenant-less filament URLs return 404, never a database 500', function () {
    $this->seed(ScreenshotSeeder::class);
    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();

    // "products" would previously be bound as the tenant id and raise a
    // PostgreSQL type error (HTTP 500). With slug route keys it is a 404.
    $this->actingAs($owner)->get('/admin/products')->assertNotFound();
    $this->actingAs($owner)->get('/admin/table-sessions')->assertNotFound();
    $this->actingAs($owner)->get('/admin/no-such-tenant/products')->assertNotFound();
});
