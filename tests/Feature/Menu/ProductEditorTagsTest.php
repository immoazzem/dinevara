<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Menu\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\ScreenshotSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

test('product editor saves dietary tags, allergens and verification', function () {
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

    $category = Category::withoutTenantScope()->where('tenant_id', $tenant->id)->firstOrFail();

    Livewire::test(CreateProduct::class)
        ->fillForm([
            'category_id' => $category->id,
            'name_en' => 'Editor Test Dish',
            'name_bn' => 'এডিটর পরীক্ষা',
            'price_minor' => 30000,
            'station' => 'kitchen',
            'dietary_tags' => ['vegetarian', 'halal'],
            'allergens' => ['milk'],
            'allergens_verified' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::withoutTenantScope()->where('name_en', 'Editor Test Dish')->firstOrFail();
    expect($product->dietary_tags)->toBe(['vegetarian', 'halal'])
        ->and($product->allergens)->toBe(['milk'])
        ->and($product->allergens_verified)->toBeTrue();

    // Public menu dietary filter now finds it; verified allergens show.
    $this->get('/r/dhaka-darbar/menu?dietary=vegetarian')
        ->assertOk()
        ->assertSee('এডিটর পরীক্ষা')
        ->assertSee('milk');
});
