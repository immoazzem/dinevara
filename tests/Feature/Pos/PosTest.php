<?php

use App\Modules\Billing\Models\Invoice;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Ordering\Models\Order;
use App\Modules\Pos\Livewire\PosScreen;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Str;
use Livewire\Livewire;

test('pos flow: pay before serving keeps table open until kitchen finishes (spec 8.2)', function () {
    [$tenant, $branch, $biryani] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $table = DiningTable::query()->where('branch_id', $branch->id)->where('name', 'T1')->orderBy('id')->firstOrFail();
    app(TenantContext::class)->setBranch($branch);

    $component = Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->call('addProduct', $biryani->id)
        ->call('addProduct', $biryani->id)
        ->assertSee('Chicken Biryani')
        ->call('placeOrder')
        ->assertSee('fired to kitchen')
        ->call('bill')
        ->assertSee('Invoice #1')
        ->set('tendered', '600')
        ->call('pay')
        ->assertSee('Kitchen is still working');

    $invoice = Invoice::query()->firstOrFail();
    expect($invoice->status)->toBe('paid')
        ->and($invoice->total_minor)->toBe(58800) // 56000 + 5% VAT
        ->and($table->fresh()->status_cache)->toBe('occupied');

    // Kitchen serves everything; now the table may close.
    $order = Order::query()->firstOrFail();
    foreach ($order->kitchenTickets as $ticket) {
        foreach ($ticket->items as $ticketItem) {
            app(KitchenActions::class)->startItem($ticketItem);
            app(KitchenActions::class)->readyItem($ticketItem->fresh());
            app(KitchenActions::class)->serveItem($ticketItem->fresh());
        }
    }

    $component->call('closeTable')->assertSee('Table closed.');
    expect($table->fresh()->status_cache)->toBe('free');
});

test('manager override closes a paid table before serving; cashier cannot override', function () {
    [$tenant, $branch, $biryani] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $table = DiningTable::query()->where('branch_id', $branch->id)->where('name', 'T1')->orderBy('id')->firstOrFail();
    app(TenantContext::class)->setBranch($branch);

    // billingWorld's acting membership is a cashier: override must fail.
    $component = Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->call('addProduct', $biryani->id)
        ->call('placeOrder')
        ->call('bill')
        ->set('tendered', '300')
        ->call('pay')
        ->assertSee('Kitchen is still working')
        ->call('overrideClose')
        ->assertSee('Only a manager or owner may override');

    expect($table->fresh()->status_cache)->toBe('occupied');

    // Switch the acting membership to a manager and override succeeds.
    $manager = TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create(['name' => 'Mgr', 'email' => 'mgr-'.Str::random(8).'@test.local', 'password' => 'password'])->id,
        'role' => 'manager',
        'status' => 'active',
        'branch_id' => $branch->id,
    ]);
    app(TenantContext::class)->setMembership($manager);

    $component->set('overrideReason', 'Guest left; food packed to go')
        ->call('overrideClose')
        ->assertSee('manager override');

    expect($table->fresh()->status_cache)->toBe('free');
});
