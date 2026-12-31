<?php

use App\Modules\Billing\Actions\CashActions;
use App\Modules\Billing\Models\CashRegister;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Shared ordering world. This lives in Pest.php rather than in
 * OrderTest.php: several suites (Billing, Kitchen, POS, Floor)
 * build on it, and a helper defined in another test file is only
 * available when Pest happens to load that file first — running
 * e.g. tests/Feature/Billing/ConcurrencyTest.php on its own
 * failed with "Call to undefined function billingWorld()".
 *
 * @return array<int, mixed>
 */
function orderWorld(): array
{
    $tenant = Tenant::factory()->create();
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    app(TenantContext::class)->set($tenant);
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $biryani = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name_en' => 'Chicken Biryani', 'price_minor' => 28000, 'station' => 'kitchen']);
    $kebab = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name_en' => 'Seekh Kebab', 'price_minor' => 38000, 'station' => 'grill']);

    return [$tenant, $branch, $biryani, $kebab];
}

/**
 * Shared billing world: orderWorld plus an acting cashier, an
 * open table session and an open cash register. The cashier's
 * email is unique per world — genuine-concurrency tests commit
 * their world and delete only the tenant afterwards, so a fixed
 * actor email would collide with the leaked user row on the
 * next billingWorld() in the same run.
 *
 * @return array<int, mixed>
 */
function billingWorld(): array
{
    [$tenant, $branch, $biryani, $kebab] = orderWorld();
    // The POS always runs as an authenticated staff member; the
    // acting membership here is a cashier (billing.charge).
    $cashier = TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create(['name' => 'Cashier', 'email' => 'cashier-'.Str::random(8).'@test.local', 'password' => 'password'])->id,
        'role' => 'cashier',
        'status' => 'active',
        'branch_id' => $branch->id,
    ]);
    app(TenantContext::class)->setMembership($cashier);
    $table = DiningTable::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'T1']);
    $session = app(TableSessionActions::class)->open($table, 2, null);
    $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Counter']);
    $cashSession = app(CashActions::class)->openRegister($register, 100000, $cashier);

    return [$tenant, $branch, $biryani, $kebab, $session, $cashSession, $cashier];
}
