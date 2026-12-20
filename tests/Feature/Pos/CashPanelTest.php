<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\CashRegisterSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Pos\Livewire\CashPanel;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Livewire\Livewire;

function cpManager($tenant, $branch): TenantMembership
{
    $manager = TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create(['name' => 'CP Manager', 'email' => 'cp-manager-'.Str::random(6).'@test.local', 'password' => 'password'])->id,
        'role' => 'manager',
        'status' => 'active',
        'branch_id' => $branch->id,
    ]);
    app(TenantContext::class)->setMembership($manager);

    return $manager;
}

test('cashier opens and counts; manager records movement and closes with variance', function () {
    [$tenant, $branch] = orderWorld();
    $cashierMembership = TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create(['name' => 'CP Cashier', 'email' => 'cp-cashier-'.Str::random(6).'@test.local', 'password' => 'password'])->id,
        'role' => 'cashier',
        'status' => 'active',
        'branch_id' => $branch->id,
    ]);
    app(TenantContext::class)->setMembership($cashierMembership);
    app(TenantContext::class)->setBranch($branch);

    $component = Livewire::test(CashPanel::class)
        ->set('openingFloat', '750.50')
        ->call('openRegister')
        ->assertSee('Register opened with ৳750.50')
        ->assertDontSee('Record movement')
        ->assertDontSee('Close & reconcile');

    $session = CashRegisterSession::query()->where('status', 'open')->firstOrFail();
    expect($session->opening_float_minor)->toBe(75050);

    // Movements are a manager control.
    cpManager($tenant, $branch);
    $component->set('movementType', 'out')
        ->set('movementAmount', '50')
        ->set('movementReason', 'Ice purchase')
        ->call('recordMovement')
        ->assertSee('Cash movement recorded.');

    // Cashier counts; the session stays open for the manager.
    $cashier = $cashierMembership;
    app(TenantContext::class)->setMembership($cashier);
    $component->set('countedCash', '700')
        ->call('recordCount')
        ->assertSee('Count recorded');

    $counted = $session->fresh();
    expect($counted->status)->toBe('open')
        ->and($counted->counted_cash_minor)->toBe(70000)
        ->and($counted->counted_by)->toBe($cashier->id);

    // Expected: 75050 - 5000 = 70050. Count 700.00 -> variance -50.
    cpManager($tenant, $branch);
    $component->call('closeRegister')
        ->assertSee('variance -৳0.50');

    $closed = $session->fresh();
    expect($closed->status)->toBe('closed')
        ->and($closed->expected_cash_minor)->toBe(70050)
        ->and($closed->counted_cash_minor)->toBe(70000)
        ->and($closed->variance_minor)->toBe(-50);
});

test('z-report renders for a manager and stays hidden from the cashier', function () {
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

    // Cashier: session summary only, no financial report.
    Livewire::test(CashPanel::class)
        ->assertSee('Expected cash now')
        ->assertDontSee('Z-report');

    cpManager($tenant, $branch);
    Livewire::test(CashPanel::class)
        ->assertSee('Z-report')
        ->assertSee('Invoices issued')
        ->assertSee('Collected');
});

test('invalid float input is rejected with a clear message', function () {
    [$tenant, $branch] = orderWorld();
    app(TenantContext::class)->setMembership(TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create(['name' => 'CP Cashier 2', 'email' => 'cp-cashier2-'.Str::random(6).'@test.local', 'password' => 'password'])->id,
        'role' => 'cashier',
        'status' => 'active',
        'branch_id' => $branch->id,
    ]));
    app(TenantContext::class)->setBranch($branch);

    Livewire::test(CashPanel::class)
        ->set('openingFloat', 'abc')
        ->call('openRegister')
        ->assertSee('Enter the opening float as a number');

    expect(CashRegisterSession::query()->count())->toBe(0);
});
