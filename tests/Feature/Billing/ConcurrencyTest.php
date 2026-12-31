<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

test('two payments racing one invoice cannot over-allocate', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);

    // First cashier takes 20000 of the 28000 balance.
    app(BillingActions::class)->recordPayment($branch, 'cash', 20000, [$invoice->id => 20000], (string) Str::uuid());

    // Second cashier's screen still shows the old 28000 balance and tries
    // to take it all: the transactional balance check must reject it.
    expect(fn () => app(BillingActions::class)->recordPayment($branch, 'bkash', 28000, [$invoice->id => 28000], (string) Str::uuid()))
        ->toThrow(ValidationException::class);

    expect(Invoice::find($invoice->id)->paid_minor_cache)->toBe(20000);

    // The correct remaining amount succeeds.
    app(BillingActions::class)->recordPayment($branch, 'bkash', 8000, [$invoice->id => 8000], (string) Str::uuid());
    expect(Invoice::find($invoice->id)->status)->toBe('paid');
});

test('a payment can allocate across two invoices atomically', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    [$a, $b] = $order->items->pluck('id')->all();
    [$inv1, $inv2] = app(BillingActions::class)->splitByItems($session, [[$a], [$b]]);

    app(BillingActions::class)->recordPayment($branch, 'cash', 66000, [
        $inv1->id => 28000,
        $inv2->id => 38000,
    ], (string) Str::uuid(), tenderedMinor: 70000);

    expect($inv1->fresh()->status)->toBe('paid')
        ->and($inv2->fresh()->status)->toBe('paid');
});

test('voiding a paid invoice is rejected; voiding an unpaid one frees its items', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);

    $manager = TenantMembership::create([
        'tenant_id' => $branch->tenant_id,
        'user_id' => User::create(['name' => 'Mgr2', 'email' => 'mgr2-'.Str::random(8).'@test.local', 'password' => 'password'])->id,
        'role' => 'manager',
        'status' => 'active',
    ]);

    $voided = app(BillingActions::class)->voidInvoice($invoice, 'wrong table', $manager);
    expect($voided->status)->toBe('voided');

    // Items become billable again under a new invoice number.
    $reissued = app(BillingActions::class)->issueForSession($session);
    expect($reissued->invoice_no)->toBe(2)
        ->and($reissued->total_minor)->toBe(28000);

    app(BillingActions::class)->recordPayment($branch, 'cash', 28000, [$reissued->id => 28000], (string) Str::uuid());
    expect(fn () => app(BillingActions::class)->voidInvoice($reissued->fresh(), 'too late', $manager))
        ->toThrow(ValidationException::class);
});
