<?php

use App\Modules\Menu\Models\BranchProduct;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\ModifierGroup;
use App\Modules\Menu\Models\Product;
use App\Modules\Menu\Services\MenuService;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\FoundationSeeder;
use Database\Seeders\MenuSeeder;
use Illuminate\Validation\ValidationException;

function menuWorld(): array
{
    $tenant = Tenant::factory()->create();
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    app(TenantContext::class)->set($tenant);

    return [$tenant, $branch];
}

test('branch price override wins over base price', function () {
    [$tenant, $branch] = menuWorld();
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $product = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'price_minor' => 45000]);

    expect($product->priceForBranch($branch))->toBe(45000);

    BranchProduct::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'price_override_minor' => 48000]);
    $product->load('branchProducts');

    expect($product->priceForBranch($branch))->toBe(48000);
});

test('86 and branch unavailability close ordering', function () {
    [$tenant, $branch] = menuWorld();
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $product = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id]);

    expect($product->isOrderableAt($branch))->toBeTrue();

    BranchProduct::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'is_available' => false]);
    $product->load('branchProducts');
    expect($product->isOrderableAt($branch))->toBeFalse();

    $product->update(['is_available' => false]);
    expect($product->isOrderableAt($branch))->toBeFalse();

    expect(fn () => app(MenuService::class)->priceLine($branch, $product->id, 1))
        ->toThrow(ValidationException::class);
});

test('priceLine computes server-side totals with modifiers', function () {
    [$tenant, $branch] = menuWorld();
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $product = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'price_minor' => 45000]);
    $group = ModifierGroup::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'name_en' => 'Extras', 'name_bn' => 'অতিরিক্ত', 'max_select' => 2]);
    $egg = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'Extra egg', 'name_bn' => 'ডিম', 'price_delta_minor' => 3000]);

    $line = app(MenuService::class)->priceLine($branch, $product->id, 2, [$egg->id]);

    expect($line['unit_price_minor'])->toBe(48000)
        ->and($line['line_total_minor'])->toBe(96000);
});

test('required modifier groups and max selections are enforced', function () {
    [$tenant, $branch] = menuWorld();
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $product = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id]);
    $group = ModifierGroup::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'name_en' => 'Size', 'name_bn' => 'সাইজ', 'min_select' => 1, 'max_select' => 1, 'is_required' => true]);
    $small = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'Small', 'name_bn' => 'ছোট']);
    $large = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'Large', 'name_bn' => 'বড়', 'price_delta_minor' => 5000]);

    expect(fn () => app(MenuService::class)->priceLine($branch, $product->id, 1, []))
        ->toThrow(ValidationException::class);
    expect(fn () => app(MenuService::class)->priceLine($branch, $product->id, 1, [$small->id, $large->id]))
        ->toThrow(ValidationException::class);

    $line = app(MenuService::class)->priceLine($branch, $product->id, 1, [$large->id]);
    expect($line['unit_price_minor'])->toBe($product->price_minor + 5000);
});

test('menu data is tenant isolated with overlapping names', function () {
    [$tenantA, $branchA] = menuWorld();
    $categoryA = Category::factory()->create(['tenant_id' => $tenantA->id, 'name_en' => 'Biryani']);
    Product::factory()->create(['tenant_id' => $tenantA->id, 'category_id' => $categoryA->id, 'name_en' => 'Chicken Biryani']);

    $tenantB = Tenant::factory()->create();
    app(TenantContext::class)->set($tenantB);
    $categoryB = Category::factory()->create(['tenant_id' => $tenantB->id, 'name_en' => 'Biryani']);
    Product::factory()->create(['tenant_id' => $tenantB->id, 'category_id' => $categoryB->id, 'name_en' => 'Chicken Biryani']);

    expect(Product::query()->count())->toBe(1)
        ->and(Category::query()->count())->toBe(1);

    app(TenantContext::class)->set($tenantA);
    expect(Product::query()->count())->toBe(1);
});

test('menu seeder creates a bilingual demo menu', function () {
    $this->seed(FoundationSeeder::class);
    $this->seed(MenuSeeder::class);

    $tenant = Tenant::query()->where('slug', 'dhaka-darbar')->firstOrFail();
    app(TenantContext::class)->set($tenant);

    expect(Category::query()->count())->toBe(5)
        ->and(Product::query()->count())->toBe(15)
        ->and(Product::query()->where('name_bn', 'মাটন কাচ্চি বিরিয়ানি')->exists())->toBeTrue();

    $banani = $tenant->branches()->where('slug', 'banani')->firstOrFail();
    $kacchi = Product::query()->where('name_en', 'Mutton Kacchi Biryani')->with('branchProducts')->firstOrFail();
    expect($kacchi->priceForBranch($banani))->toBe(48000);

    $firni = Product::query()->where('name_en', 'Firni')->with('branchProducts')->firstOrFail();
    expect($firni->isOrderableAt($banani))->toBeFalse();
});
