<?php

use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Payment;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\ModifierGroup;
use App\Modules\Ordering\Models\Order;
use App\Modules\Pos\Livewire\PosScreen;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Livewire\Livewire;

function posSetup(): array
{
    [$tenant, $branch, $biryani, $kebab] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    app(TenantContext::class)->setBranch($branch);
    $table = DiningTable::query()->where('branch_id', $branch->id)->where('name', 'T1')->orderBy('id')->firstOrFail();

    return [$tenant, $branch, $biryani, $kebab, $table];
}

test('modifier picker enforces required groups and prices extras', function () {
    [, $branch, $biryani, , $table] = posSetup();
    $group = ModifierGroup::create([
        'tenant_id' => $branch->tenant_id, 'product_id' => $biryani->id,
        'name_en' => 'Spice', 'name_bn' => 'ঝাল', 'is_required' => true, 'min_select' => 1, 'max_select' => 1,
    ]);
    $hot = Modifier::create(['tenant_id' => $branch->tenant_id, 'modifier_group_id' => $group->id, 'name_en' => 'Hot', 'name_bn' => 'ঝাল বেশি', 'price_delta_minor' => 0]);
    $extras = ModifierGroup::create([
        'tenant_id' => $branch->tenant_id, 'product_id' => $biryani->id,
        'name_en' => 'Extras', 'name_bn' => 'অতিরিক্ত', 'is_required' => false, 'min_select' => 0, 'max_select' => 2,
    ]);
    $egg = Modifier::create(['tenant_id' => $branch->tenant_id, 'modifier_group_id' => $extras->id, 'name_en' => 'Egg', 'name_bn' => 'ডিম', 'price_delta_minor' => 3000]);

    $component = Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->call('addProduct', $biryani->id)
        ->assertSee('choose options')
        ->call('confirmPicker')
        ->assertSee('Spice'); // required group not yet satisfied

    $component->call('toggleModifier', $group->id, $hot->id)
        ->call('toggleModifier', $extras->id, $egg->id)
        ->call('confirmPicker')
        ->assertSee('ডিম');

    // Cart total = 28000 + 3000 egg.
    $component->assertSee('৳310.00');

    // Edit the line: remove the egg.
    $component->call('editLine', 0)
        ->call('toggleModifier', $extras->id, $egg->id)
        ->call('confirmPicker');
    $component->assertSee('৳280.00');

    $component->call('placeOrder')->assertSee('fired to kitchen');
    $order = Order::query()->firstOrFail();
    expect($order->subtotalMinor())->toBe(28000);
});

test('takeaway ordering bills and pays without a table', function () {
    [, , $biryani] = posSetup();

    Livewire::test(PosScreen::class)
        ->call('setMode', 'takeaway')
        ->call('addProduct', $biryani->id)
        ->call('placeOrder')
        ->assertSee('fired to kitchen')
        ->call('bill')
        ->assertSee('Invoice #1')
        ->set('tendered', '280.00')
        ->call('pay')
        ->assertSee('Paid.');

    $invoice = Invoice::query()->firstOrFail();
    expect($invoice->status)->toBe('paid')
        ->and($invoice->table_session_id)->toBeNull()
        ->and(Order::query()->firstOrFail()->table_session_id)->toBeNull();
});

test('issued invoice can be reopened and paid after a fresh page load', function () {
    [, , $biryani, , $table] = posSetup();

    Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->call('addProduct', $biryani->id)
        ->call('placeOrder')
        ->call('bill');

    // Simulate navigation/refresh: a brand-new component instance.
    $invoice = Invoice::query()->firstOrFail();
    Livewire::test(PosScreen::class)
        ->assertSee('Open invoices')
        ->call('selectInvoice', $invoice->id)
        ->assertSee('Invoice #'.$invoice->invoice_no)
        ->set('tendered', '300')
        ->call('pay')
        ->assertSee('Paid.');

    expect($invoice->fresh()->status)->toBe('paid');
});

test('repeated payment submission with the same attempt key cannot duplicate', function () {
    [, , $biryani, , $table] = posSetup();

    $component = Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->call('addProduct', $biryani->id)
        ->call('placeOrder')
        ->call('bill')
        ->set('tendered', '280');

    // Capture the stable attempt key, pay, then replay the same attempt
    // (double-tap / retry) by restoring the key and paying again.
    $key = $component->get('paymentKey');
    $component->call('pay')->assertSee('Paid.');
    expect(Payment::query()->count())->toBe(1);

    $component->set('paymentKey', $key)->call('pay');
    expect(Payment::query()->count())->toBe(1)
        ->and(Invoice::query()->firstOrFail()->paid_minor_cache)->toBe(28000);
});

test('discount and split-evenly are usable from the POS', function () {
    [, , $biryani, , $table] = posSetup();

    Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->call('addProduct', $biryani->id)
        ->call('placeOrder')
        ->set('discountPercent', '10')
        ->set('splitCount', 2)
        ->call('splitEvenly')
        ->assertSee('Split into 2 invoices');

    $invoices = Invoice::query()->orderBy('id')->get();
    expect($invoices)->toHaveCount(2)
        ->and($invoices->sum('total_minor'))->toBe(25200) // 28000 - 10%
        ->and($invoices[0]->total_minor)->toBe(12600);
});

test('tendered amounts parse decimal strings exactly', function () {
    [, , $biryani, , $table] = posSetup();

    Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->call('addProduct', $biryani->id)
        ->call('placeOrder')
        ->call('bill')
        ->set('tendered', '280.55')
        ->call('pay')
        ->assertSee('Change: ৳0.55');

    $payment = Payment::query()->firstOrFail();
    expect($payment->tendered_minor)->toBe(28055)
        ->and($payment->change_minor)->toBe(55);
});
