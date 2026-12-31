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
    expect(Invoice::find($invoice->id)->fresh()->status)->toBe('paid');
});

test('stale discount on a settled invoice is rejected', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);
    $owner = TenantMembership::where('role', 'owner')->first()->user;

    app(BillingActions::class)->recordPayment($branch, 'cash', 28000, [$invoice->id => 28000], (string) Str::uuid());

    // Discount after settlement would unbalance paid vs payable.
    expect(fn () => app(BillingActions::class)->applyDiscount($invoice->fresh(), 'percent', 1000, $owner))
        ->toThrow(ValidationException::class);
});

test('refund racing itself cannot double-refund', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);
    $payment = app(BillingActions::class)->recordPayment($branch, 'cash', 28000, [$invoice->id => 28000], (string) Str::uuid());
    $owner = User::find(TenantMembership::where('role', 'owner')->first()->user_id);

    app(BillingActions::class)->refund($payment, 28000, 'cash', 'full refund', $owner);

    expect(fn () => app(BillingActions::class)->refund($payment->fresh(), 1, 'cash', 'again', $owner))
        ->toThrow(ValidationException::class);
});

test('refund exceeding the payment amount is rejected', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);
    $payment = app(BillingActions::class)->recordPayment($branch, 'cash', 10000, [$invoice->id => 10000], (string) Str::uuid());
    $owner = User::find(TenantMembership::where('role', 'owner')->first()->user_id);

    expect(fn () => app(BillingActions::class)->refund($payment, 10001, 'cash', 'too much', $owner))
        ->toThrow(ValidationException::class);
});
