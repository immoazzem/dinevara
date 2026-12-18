<?php

use App\Modules\Cms\Filament\Resources\MediaResource\Pages\CreateMedia;
use App\Modules\Cms\Filament\Resources\MediaResource\Pages\EditMedia;
use App\Modules\Cms\MediaService;
use App\Modules\Cms\Models\Media;
use App\Modules\Cms\Models\SiteContent;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Menu\Models\Product;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ScreenshotSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function seededTenant(): Tenant
{
    return Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
}

function userWithRole(string $role, string $status = 'active'): User
{
    $tenant = seededTenant();
    $user = User::factory()->create();
    TenantMembership::withoutTenantScope()->create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'role' => $role,
        'status' => $status,
        'joined_at' => now(),
    ]);

    return $user;
}

test('branch context persists across menu, item, filters and language toggle', function () {
    $this->seed(ScreenshotSeeder::class);
    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();

    // Banani charges ৳480 for kacchi and 86s firni.
    $this->get('/r/dhaka-darbar/menu?branch=banani')
        ->assertOk()
        ->assertSee('৳480.00')
        ->assertSee('branch=banani') // item links + hidden filter field keep the branch
        ->assertSee('name="branch" value="banani"', false);

    // Item page keeps Banani pricing, via the link and via the session.
    $this->get("/r/dhaka-darbar/menu/{$kacchi->id}?branch=banani")
        ->assertOk()->assertSee('৳480.00');
    $this->get("/r/dhaka-darbar/menu/{$kacchi->id}")
        ->assertOk()->assertSee('৳480.00');

    // Language toggle preserves the branch.
    $this->get('/r/dhaka-darbar/menu?branch=banani')
        ->assertSee('branch=banani', false)
        ->assertSee('lang=en', false);

    // Switching back to Main restores ৳450.
    $this->get('/r/dhaka-darbar/menu?branch=main')->assertOk()->assertSee('৳450.00');
});

test('unconfirmed allergen data is never shown as allergen-free and filters exclude it', function () {
    $this->seed(ScreenshotSeeder::class);
    $borhani = Product::withoutTenantScope()->where('name_en', 'Borhani')->orderBy('id')->firstOrFail();
    $beef = Product::withoutTenantScope()->where('name_en', 'Beef Biryani')->orderBy('id')->firstOrFail();

    expect($borhani->allergens_verified)->toBeFalse()
        ->and($beef->allergens_verified)->toBeTrue();

    $this->get("/r/dhaka-darbar/menu/{$borhani->id}")
        ->assertOk()->assertSee('নিশ্চিত নয়');
    $this->get("/r/dhaka-darbar/menu/{$beef->id}")
        ->assertOk()->assertSee('তালিকাভুক্ত অ্যালার্জেন নেই');

    // Avoid-milk filter: kacchi (contains milk) and borhani
    // (unconfirmed) are both excluded; beef biryani stays.
    $this->get('/r/dhaka-darbar/menu?avoid=milk')
        ->assertOk()
        ->assertSee('বিফ বিরিয়ানি')
        ->assertDontSee('মাটন কাচ্চি বিরিয়ানি')
        ->assertDontSee('বোরহানি')
        ->assertSee('শুধু নিশ্চিত অ্যালার্জেন তথ্য');
});

test('tenant default language is respected with bengali fallback', function () {
    $this->seed(ScreenshotSeeder::class);
    $tenant = seededTenant();

    $this->get('/r/dhaka-darbar')->assertOk()->assertSee('ঢাকার প্রিয় কাচ্চি');

    $tenant->update(['default_locale' => 'en']);
    $this->get('/r/dhaka-darbar')->assertOk()->assertSee('Dhaka’s beloved kacchi, cooked slow.');
});

test('cms admin requires an active owner or manager membership', function () {
    $this->seed(ScreenshotSeeder::class);
    $tenant = seededTenant();

    $manager = userWithRole('manager');
    $this->actingAs($manager)->get("/admin/{$tenant->slug}/site-contents")->assertOk();
    $this->actingAs($manager)->get("/admin/{$tenant->slug}/media")->assertOk();

    $cashier = userWithRole('cashier');
    $this->actingAs($cashier)->get("/admin/{$tenant->slug}/site-contents")->assertForbidden();
    $this->actingAs($cashier)->get("/admin/{$tenant->slug}/media")->assertForbidden();

    $suspendedOwner = userWithRole('owner', 'suspended');
    $this->actingAs($suspendedOwner)->get("/admin/{$tenant->slug}/site-contents")->assertForbidden();

    // Owner of another tenant cannot open this tenant's CMS.
    $otherOwner = User::where('email', 'owner@chawkbazar-kitchen.test')->firstOrFail();
    // Filament redirects a user who cannot access this tenant away
    // from its panel instead of rendering the CMS.
    $this->actingAs($otherOwner)->get("/admin/{$tenant->slug}/site-contents")->assertRedirect();
});

test('draft preview requires cms editing permission, not mere membership', function () {
    $this->seed(ScreenshotSeeder::class);
    $tenant = seededTenant();

    $hero = SiteContent::withoutTenantScope()
        ->where('tenant_id', $tenant->id)->where('section_key', 'hero')->where('locale', 'bn')->firstOrFail();
    $content = $hero->content;
    $content['headline'] = 'গোপন খসড়া';
    $hero->update(['content' => $content]);

    $cashier = userWithRole('cashier');
    $this->actingAs($cashier)->get('/r/dhaka-darbar?preview=1')->assertOk()->assertDontSee('গোপন খসড়া');

    $suspendedOwner = userWithRole('owner', 'suspended');
    $this->actingAs($suspendedOwner)->get('/r/dhaka-darbar?preview=1')->assertOk()->assertDontSee('গোপন খসড়া');

    $manager = userWithRole('manager');
    $this->actingAs($manager)->get('/r/dhaka-darbar?preview=1')->assertOk()->assertSee('গোপন খসড়া');
});

test('media upload through filament stores validated image with variants, edits and deletes', function () {
    $this->seed(ScreenshotSeeder::class);
    $tenant = seededTenant();
    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    $this->actingAs($owner);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($tenant);
    $context = app(TenantContext::class);
    $context->set($tenant);
    $context->setMembership(TenantMembership::withoutTenantScope()
        ->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->firstOrFail());

    $file = UploadedFile::fake()->image('photo.jpg', 1200, 800);

    Livewire::test(CreateMedia::class)
        ->fillForm(['upload' => $file, 'alt_en' => 'Uploaded test dish', 'alt_bn' => 'আপলোড পরীক্ষা'])
        ->call('create')
        ->assertHasNoFormErrors();

    $media = Media::withoutTenantScope()->where('alt_en', 'Uploaded test dish')->firstOrFail();
    expect($media->path)->toStartWith('media/'.$tenant->id.'/')
        ->and($media->path)->toEndWith('.jpg')
        ->and($media->mime)->toBe('image/jpeg')
        ->and($media->width)->toBe(1200);
    Storage::disk('public')->assertExists($media->path);
    if (extension_loaded('gd')) {
        expect($media->variants)->toHaveKeys(['thumb', 'medium']);
        Storage::disk('public')->assertExists($media->variants['thumb']);
    }

    // Edit alt text, then delete removes original and variants.
    Livewire::test(EditMedia::class, ['record' => $media->id])
        ->fillForm(['alt_en' => 'Edited alt'])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($media->fresh()->alt_en)->toBe('Edited alt');

    Livewire::test(EditMedia::class, ['record' => $media->id])
        ->callAction('delete');
    expect(Media::withoutTenantScope()->find($media->id))->toBeNull();
    Storage::disk('public')->assertMissing($media->path);
});

test('media service derives the stored extension from the validated image type', function () {
    $this->seed(ScreenshotSeeder::class);
    $tenant = seededTenant();

    // JPEG bytes with a .png client name must be stored as .jpg.
    $tmp = tempnam(sys_get_temp_dir(), 'img');
    $img = imagecreatetruecolor(64, 64);
    imagejpeg($img, $tmp, 90);
    $file = new UploadedFile($tmp, 'photo.png', 'image/jpeg', null, true);

    $media = app(MediaService::class)->storeUploaded($file, $tenant);
    expect($media->path)->toEndWith('.jpg')->and($media->mime)->toBe('image/jpeg');
});

test('database seeder builds the complete demo website', function () {
    $this->seed(DatabaseSeeder::class);

    $this->get('/r/dhaka-darbar')->assertOk()->assertSee('ঢাকার প্রিয় কাচ্চি');
    $this->get('/r/dhaka-darbar/menu')->assertOk()->assertSee('মাটন কাচ্চি বিরিয়ানি');
    expect(SiteContent::withoutTenantScope()->where('is_published', true)->count())->toBeGreaterThan(0);
});
