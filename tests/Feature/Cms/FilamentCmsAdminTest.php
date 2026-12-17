<?php

use App\Modules\Cms\Models\SiteContent;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;
use Database\Seeders\ScreenshotSeeder;

test('filament website admin lists site content and media for the tenant', function () {
    $this->seed(ScreenshotSeeder::class);
    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();

    $this->actingAs($owner)
        ->get("/admin/{$tenant->slug}/site-contents")
        ->assertOk()
        ->assertSee('hero');

    $this->actingAs($owner)
        ->get("/admin/{$tenant->slug}/media")
        ->assertOk();
});

test('owner preview renders drafts while guests see published content', function () {
    $this->seed(ScreenshotSeeder::class);
    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();

    $hero = SiteContent::withoutTenantScope()
        ->where('tenant_id', $tenant->id)->where('section_key', 'hero')->where('locale', 'bn')->firstOrFail();
    $content = $hero->content;
    $content['headline'] = 'খসড়া হেডলাইন';
    $hero->update(['content' => $content]);

    $this->get('/r/dhaka-darbar?preview=1')->assertOk()->assertDontSee('খসড়া হেডলাইন');
    $this->actingAs($owner)->get('/r/dhaka-darbar?preview=1')->assertOk()->assertSee('খসড়া হেডলাইন')->assertSee('প্রিভিউ');
});
