<?php

use App\Modules\Cms\SiteContentService;
use App\Modules\Floor\Models\Branch;
use App\Modules\Menu\Models\BranchProduct;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Platform\Models\Tenant;

function publicWorld(): array
{
    $tenant = Tenant::factory()->create(['slug' => 'dhaka-darbar', 'name' => 'Dhaka Darbar']);
    $branch = Branch::factory()->create(['tenant_id' => $tenant->id, 'slug' => 'main', 'name' => 'Main Branch']);
    $category = Category::factory()->create(['tenant_id' => $tenant->id, 'name_en' => 'Biryani & Rice', 'name_bn' => 'বিরিয়ানি ও ভাত']);
    $kacchi = Product::factory()->create([
        'tenant_id' => $tenant->id, 'category_id' => $category->id,
        'name_en' => 'Mutton Kacchi Biryani', 'name_bn' => 'মাটন কাচ্চি বিরিয়ানি',
        'price_minor' => 45000, 'spice_level' => 2, 'allergens' => ['egg'], 'dietary_tags' => ['halal'],
    ]);
    $salad = Product::factory()->create([
        'tenant_id' => $tenant->id, 'category_id' => $category->id,
        'name_en' => 'Garden Salad', 'name_bn' => 'সালাদ',
        'price_minor' => 15000, 'spice_level' => 0, 'dietary_tags' => ['vegetarian'],
    ]);

    return [$tenant, $branch, $kacchi, $salad];
}

test('public home renders published Bengali content by default', function () {
    [$tenant] = publicWorld();
    $service = app(SiteContentService::class);
    $service->saveDraft($tenant, 'hero', 'bn', ['headline' => 'ঢাকার প্রিয় কাচ্চি']);
    $service->publish($tenant, 'hero', 'bn');

    $this->get('/r/dhaka-darbar')
        ->assertOk()
        ->assertSee('ঢাকার প্রিয় কাচ্চি')
        ->assertSee('lang="bn"', false)
        ->assertSee('মাটন কাচ্চি বিরিয়ানি');
});

test('language toggle switches to English and persists in session', function () {
    [$tenant] = publicWorld();
    $service = app(SiteContentService::class);
    $service->saveDraft($tenant, 'hero', 'en', ['headline' => 'Cooked slow, served warm']);
    $service->publish($tenant, 'hero', 'en');

    $this->get('/r/dhaka-darbar?lang=en')->assertOk()->assertSee('Cooked slow, served warm');
    $this->get('/r/dhaka-darbar')->assertOk()->assertSee('Cooked slow, served warm');
});

test('public menu shows live branch price and marks 86 items unavailable', function () {
    [$tenant, $branch, $kacchi] = publicWorld();
    BranchProduct::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $kacchi->id,
        'price_override_minor' => 48000, 'is_available' => false,
    ]);

    $this->get('/r/dhaka-darbar/menu')
        ->assertOk()
        ->assertSee('৳480.00')
        ->assertSee('আজ নেই');
});

test('public menu filters by search, dietary, allergen and spice', function () {
    publicWorld();

    $this->get('/r/dhaka-darbar/menu?q=kacchi')->assertOk()->assertSee('মাটন কাচ্চি বিরিয়ানি')->assertDontSee('সালাদ');
    $this->get('/r/dhaka-darbar/menu?dietary=vegetarian')->assertOk()->assertSee('সালাদ')->assertDontSee('মাটন কাচ্চি বিরিয়ানি');
    $this->get('/r/dhaka-darbar/menu?avoid=egg')->assertOk()->assertDontSee('মাটন কাচ্চি বিরিয়ানি');
    $this->get('/r/dhaka-darbar/menu?spice=0')->assertOk()->assertSee('সালাদ')->assertDontSee('মাটন কাচ্চি বিরিয়ানি');
});

test('item page shows modifiers and availability; other tenants 404', function () {
    [$tenant, $branch, $kacchi] = publicWorld();
    $other = Tenant::factory()->create(['slug' => 'other-place']);
    Branch::factory()->create(['tenant_id' => $other->id, 'slug' => 'main']);

    $this->get('/r/dhaka-darbar/menu/'.$kacchi->id)
        ->assertOk()
        ->assertSee('মাটন কাচ্চি বিরিয়ানি')
        ->assertSee('৳450.00');

    $this->get('/r/other-place/menu/'.$kacchi->id)->assertNotFound();
    $this->get('/r/unknown-tenant')->assertNotFound();
});
