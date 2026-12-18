<?php

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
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
