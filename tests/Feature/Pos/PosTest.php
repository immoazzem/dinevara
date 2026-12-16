<?php

use App\Modules\Billing\Models\Invoice;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Ordering\Models\Order;
use App\Modules\Pos\Livewire\PosScreen;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Livewire\Livewire;

test('pos flow: table, order, bill, pay, close', function () {
    [$tenant, $branch, $biryani] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $table = DiningTable::query()->where('name', 'T1')->firstOrFail();
    app(TenantContext::class)->setBranch($branch);

    Livewire::test(PosScreen::class)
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
        ->assertSee('Paid. Table closed.');

    $invoice = Invoice::query()->firstOrFail();
    expect($invoice->status)->toBe('paid')
        ->and($invoice->total_minor)->toBe(58800) // 56000 + 5% VAT
        ->and(Order::query()->firstOrFail()->kitchenTickets()->count())->toBe(1)
        ->and($table->fresh()->status_cache)->toBe('free');
});
