<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\CashRegisterSession;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Pos\Livewire\CashPanel;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Livewire\Livewire;

test('cashier opens register with an entered float, records movement, closes with variance', function () {
    [$tenant, $branch] = orderWorld();
    app(TenantContext::class)->setBranch($branch);

    $component = Livewire::test(CashPanel::class)
        ->set('openingFloat', '750.50')
        ->call('openRegister')
        ->assertSee('Register opened with ৳750.50');

    $session = CashRegisterSession::query()->where('status', 'open')->firstOrFail();
    expect($session->opening_float_minor)->toBe(75050);

    $component->set('movementType', 'out')
        ->set('movementAmount', '50')
        ->set('movementReason', 'Ice purchase')
        ->call('recordMovement')
        ->assertSee('Cash movement recorded.');

    // Expected: 75050 - 5000 = 70050. Count 700.00 -> variance -50.
    $component->set('countedCash', '700')
        ->call('closeRegister')
        ->assertSee('variance -৳0.50');

    $closed = $session->fresh();
    expect($closed->status)->toBe('closed')
        ->and($closed->expected_cash_minor)->toBe(70050)
        ->and($closed->counted_cash_minor)->toBe(70000)
        ->and($closed->variance_minor)->toBe(-50);
});

test('z-report renders through the cash panel interface', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantContext::class)->setBranch($branch);
    app(PlaceOrder::class)->execute(
        $branch,
        [['product_id' => $biryani->id, 'qty' => 1]],
        (string) Str::uuid(),
        $session,
    );
    $invoice = app(BillingActions::class)->issueForSession($session);
    app(BillingActions::class)->recordPayment(
        $branch, 'cash', $invoice->total_minor, [$invoice->id => $invoice->total_minor], (string) Str::uuid(),
    );

    Livewire::test(CashPanel::class)
        ->assertSee('Z-report')
        ->assertSee('Invoices issued')
        ->assertSee('Collected');
});

test('invalid float input is rejected with a clear message', function () {
    [$tenant, $branch] = orderWorld();
    app(TenantContext::class)->setBranch($branch);

    Livewire::test(CashPanel::class)
        ->set('openingFloat', 'abc')
        ->call('openRegister')
        ->assertSee('Enter the opening float as a number');

    expect(CashRegisterSession::query()->count())->toBe(0);
});
