<?php

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Models\StockAllocation;
use App\Modules\Inventory\Models\StockDeduction;
use App\Modules\Inventory\Models\StockShortage;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Kitchen\Livewire\KitchenDisplay;
use App\Modules\Kitchen\Models\KitchenTicket;
use App\Modules\Menu\Models\BranchProduct;
use App\Modules\Menu\Models\Product;
use App\Modules\Menu\Services\MenuService;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\ScreenshotSeeder;
use Livewire\Livewire;

function kdsSetup(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = seededTenant();
    $branch = Branch::withoutTenantScope()->where('tenant_id', $tenant->id)->where('slug', 'main')->first()
        ?? Branch::withoutTenantScope()->where('tenant_id', $tenant->id)->firstOrFail();
    app(TenantContext::class)->set($tenant);
    app(TenantContext::class)->setBranch($branch);

    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    test()->actingAs($owner);
    app(TenantContext::class)->setMembership(TenantMembership::withoutTenantScope()
        ->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->firstOrFail());

    return [$tenant, $branch, $owner];
}

test('kds station boards filter tickets and expo shows readiness', function () {
    [$tenant, $branch] = kdsSetup();
    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();
    $lassi = Product::withoutTenantScope()->where('name_en', 'Sweet Lassi')->orderBy('id')->firstOrFail();

    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $kacchi->id, 'qty' => 1],
        ['product_id' => $lassi->id, 'qty' => 1],
    ], 'kds-test-1');

    expect(KitchenTicket::withoutTenantScope()->where('order_id', $order->id)->count())->toBe(2); // kitchen + bar

    Livewire::test(KitchenDisplay::class)
        ->assertSee('All stations')
        ->call('setBoard', 'bar')
        ->assertSee('মিষ্টি লাচ্ছি')
        ->assertDontSee('মাটন কাচ্চি বিরিয়ানি')
        ->call('setBoard', 'expo')
        ->assertSee('Expo — table readiness');
});

test('expo serve-all completes ready items and order rolls to served', function () {
    [$tenant, $branch] = kdsSetup();
    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'kds-test-2');
    $ticket = KitchenTicket::withoutTenantScope()->where('order_id', $order->id)->firstOrFail();
    $item = $ticket->items->first();

    app(KitchenActions::class)->readyItem($item);

    Livewire::test(KitchenDisplay::class)
        ->call('setBoard', 'expo')
        ->assertSee('Ready to serve')
        ->call('serveTicket', $ticket->id);

    expect($order->fresh()->fulfilment_status)->toBe('served')
        ->and($ticket->fresh()->status)->toBe('completed');
});

test('86 from kds hides the product everywhere and restore brings it back', function () {
    [$tenant, $branch] = kdsSetup();
    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();

    Livewire::test(KitchenDisplay::class)->call('eightySix', $kacchi->id);

    expect(BranchProduct::withoutTenantScope()->where('product_id', $kacchi->id)->where('branch_id', $branch->id)->first()->is_available)->toBeFalse()
        ->and(app(MenuService::class)->menuForBranch($branch)->flatMap->products->contains('id', $kacchi->id))->toBeFalse();

    // Public menu marks it unavailable (86 sync) and QR ordering refuses it.
    $this->get('/r/dhaka-darbar/menu')->assertOk()->assertSee('আজ নেই');

    Livewire::test(KitchenDisplay::class)->call('restore', $kacchi->id);
    expect(app(MenuService::class)->menuForBranch($branch)->flatMap->products->contains('id', $kacchi->id))->toBeTrue();
});

test('priority bump sorts rushed tickets first', function () {
    [$tenant, $branch] = kdsSetup();
    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();

    $first = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'kds-test-3');
    $second = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'kds-test-4');

    $secondTicket = KitchenTicket::withoutTenantScope()->where('order_id', $second->id)->firstOrFail();
    app(KitchenActions::class)->bumpPriority($secondTicket);

    $component = Livewire::test(KitchenDisplay::class);
    $html = $component->html();
    expect(strpos($html, 'Order #'.$second->id))->toBeLessThan(strpos($html, 'Order #'.$first->id));
});

test('kds strict stock block is visible and the serve rolls back', function () {
    [$tenant, $branch] = kdsSetup();
    $branch->forceFill(['inventory_strict_mode' => true])->save();
    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();
    $membership = app(TenantContext::class)->membership();
    $recipes = app(RecipeActions::class);
    $rice = $recipes->createIngredient($membership, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $recipe = $recipes->createRecipe($membership, $kacchi);
    $recipes->publish($membership, $recipes->createDraft($membership, $recipe, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 300_000],
    ]));

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 1]], 'kds-strict-1');
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->readyItem($ticketItem);

    // The strict-mode ValidationException must surface on the
    // board as an explanation, not vanish into a Livewire error.
    Livewire::test(KitchenDisplay::class)
        ->call('advance', $ticketItem->id)
        ->assertSee('Strict inventory')
        ->assertSee('was not served');

    expect($ticketItem->fresh()->status)->toBe('ready')
        ->and($order->items->first()->fresh()->fulfilment_status)->not->toBe('served')
        ->and(StockDeduction::query()->count())->toBe(0)
        ->and(StockAllocation::query()->count())->toBe(0)
        ->and(StockShortage::query()->count())->toBe(0);
});

test('kds serve-all partial completion explains what served and what is blocked', function () {
    [$tenant, $branch] = kdsSetup();
    $branch->forceFill(['inventory_strict_mode' => true])->save();
    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();
    $plain = Product::factory()->create([
        'tenant_id' => $tenant->id, 'category_id' => $kacchi->category_id,
        'name_en' => 'Plain Rice', 'price_minor' => 10000, 'station' => 'kitchen',
    ]);
    $membership = app(TenantContext::class)->membership();
    $recipes = app(RecipeActions::class);
    $rice = $recipes->createIngredient($membership, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $recipe = $recipes->createRecipe($membership, $kacchi);
    $recipes->publish($membership, $recipes->createDraft($membership, $recipe, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 300_000],
    ]));

    // Plain item first (no recipe, serves), kacchi second
    // (strict stock block): serve-all is per-item atomic, so
    // the board must say it partially completed.
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $plain->id, 'qty' => 1],
        ['product_id' => $kacchi->id, 'qty' => 1],
    ], 'kds-strict-2');
    $ticket = $order->kitchenTickets->first();
    foreach ($ticket->items as $item) {
        app(KitchenActions::class)->readyItem($item);
    }

    Livewire::test(KitchenDisplay::class)
        ->call('serveTicket', $ticket->id)
        ->assertSee('Serve all partially completed')
        ->assertSee('1 served, 1 still ready')
        ->assertSee('Strict inventory');

    $statuses = $ticket->items()->orderBy('id')->pluck('status')->all();
    expect($statuses)->toBe(['served', 'ready'])
        ->and(StockDeduction::query()->count())->toBe(1)
        ->and(StockAllocation::query()->count())->toBe(0)
        ->and(StockShortage::query()->count())->toBe(0);
});
