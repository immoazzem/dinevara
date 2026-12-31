<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Actions\CashActions;
use App\Modules\Billing\Models\CashRegister;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Models\Order;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use App\Support\Money;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function billingWorld(): array
{
    [$tenant, $branch, $biryani, $kebab] = orderWorld();
    // The POS always runs as an authenticated staff member; the
    // acting membership here is a cashier (billing.charge).
    $cashier = TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create(['name' => 'Cashier', 'email' => 'cashier@test.local', 'password' => 'password'])->id,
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

/** A manager membership for restricted cash operations (close, Z-report). */
function cashManager($tenant, $branch): TenantMembership
{
    return TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create(['name' => 'Cash Manager', 'email' => 'cash-manager-'.Str::random(6).'@test.local', 'password' => 'password'])->id,
        'role' => 'manager',
        'status' => 'active',
        'branch_id' => $branch->id,
    ]);
}

test('money math: percentages round half-up and splits sum exactly', function () {
    expect(Money::of(999)->percentage(500)->minor)->toBe(50) // 49.95 -> 50
        ->and(Money::of(10000)->extractVat(500)->minor)->toBe(476); // 10000*500/10500=476.19

    $shares = Money::of(10001)->splitEvenly(3);
    expect(array_map(fn (Money $m) => $m->minor, $shares))->toBe([3334, 3334, 3333]);

    $allocated = Money::of(1000)->allocate([3333, 3333, 3334]);
    expect(array_sum(array_map(fn (Money $m) => $m->minor, $allocated)))->toBe(1000);
});

test('invoice totals: discount, service charge and exclusive VAT', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'exclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);

    app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 2],   // 56000
        ['product_id' => $kebab->id, 'qty' => 1],     // 38000
    ], (string) Str::uuid(), $session);

    // subtotal 94000; 10% discount = 9400; discounted 84600;
    // service 5% = 4230; VAT 5% on 88830 = 4442 (4441.5 half-up);
    // total = 84600 + 4230 + 4442 = 93272
    $invoice = app(BillingActions::class)->issueForSession($session, discountBp: 1000);

    expect($invoice->subtotal_minor)->toBe(94000)
        ->and($invoice->discount_minor)->toBe(9400)
        ->and($invoice->service_charge_minor)->toBe(4230)
        ->and($invoice->vat_minor)->toBe(4442)
        ->and($invoice->total_minor)->toBe(93272)
        ->and($invoice->lines->sum('discount_minor'))->toBe(9400)
        ->and($invoice->lines->sum('vat_minor'))->toBe(4442)
        ->and($invoice->vat_rate_snapshot)->toBe(500)
        ->and($invoice->invoice_no)->toBe(1);
});

test('inclusive VAT is extracted for reporting', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'inclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);

    // 28000 inclusive of 5% VAT: VAT portion = 28000*500/10500 = 1333
    expect($invoice->total_minor)->toBe(28000)
        ->and($invoice->vat_minor)->toBe(1333);
});

test('cash payment with change settles the invoice and the session can close', function () {
    [, $branch, $biryani, , $session, $cashSession] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);

    expect(fn () => app(TableSessionActions::class)->close($session, null))->toThrow(ValidationException::class);

    $payment = app(BillingActions::class)->recordPayment(
        $branch, 'cash', 28000, [$invoice->id => 28000], (string) Str::uuid(), tenderedMinor: 30000,
    );

    expect($payment->change_minor)->toBe(2000)
        ->and($invoice->fresh()->status)->toBe('paid')
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0);

    // Spec 8.2: payment before serving does not close the table.
    expect(fn () => app(TableSessionActions::class)->close($session, null))->toThrow(ValidationException::class);

    $order = Order::query()->firstOrFail();
    foreach ($order->kitchenTickets as $ticket) {
        foreach ($ticket->items as $ticketItem) {
            app(KitchenActions::class)->startItem($ticketItem);
            app(KitchenActions::class)->readyItem($ticketItem->fresh());
            app(KitchenActions::class)->serveItem($ticketItem->fresh());
        }
    }

    $closed = app(TableSessionActions::class)->close($session, null);
    expect($closed->status)->toBe('closed');
});

test('partial payments and allocation limits are enforced', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 2]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);

    app(BillingActions::class)->recordPayment($branch, 'bkash', 20000, [$invoice->id => 20000], (string) Str::uuid(), reference: 'TXN123');
    expect($invoice->fresh()->status)->toBe('partially_paid')
        ->and($invoice->fresh()->balance_minor_cache)->toBe(36000);

    expect(fn () => app(BillingActions::class)->recordPayment($branch, 'nagad', 40000, [$invoice->id => 40000], (string) Str::uuid()))
        ->toThrow(ValidationException::class);

    app(BillingActions::class)->recordPayment($branch, 'nagad', 36000, [$invoice->id => 36000], (string) Str::uuid());
    expect($invoice->fresh()->status)->toBe('paid');
});

test('split evenly distributes remainder paisa deterministically', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoices = app(BillingActions::class)->splitEvenly($session, 3);

    expect(array_map(fn (Invoice $i) => $i->total_minor, $invoices))->toBe([9334, 9333, 9333])
        ->and(collect($invoices)->sum('total_minor'))->toBe(28000);
});

test('split by items partitions the bill', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);

    [$a, $b] = $order->items->pluck('id')->all();
    $invoices = app(BillingActions::class)->splitByItems($session, [[$a], [$b]]);

    expect($invoices[0]->total_minor)->toBe(28000)
        ->and($invoices[1]->total_minor)->toBe(38000);
});

test('cash reconciliation counts payments and refunds exactly once', function () {
    [$tenant, $branch, $biryani, , $session, $cashSession, $cashier] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);
    $payment = app(BillingActions::class)->recordPayment($branch, 'cash', 28000, [$invoice->id => 28000], (string) Str::uuid(), tenderedMinor: 50000);

    // float 100000 + cash kept (50000-22000=28000) = 128000
    expect($cashSession->fresh()->expectedCashMinor())->toBe(128000);

    $refund = app(BillingActions::class)->requestRefund($cashier, $payment, $invoice, 8000, 'guest_complaint', (string) Str::uuid());
    $manager = TenantMembership::create([
        'tenant_id' => $branch->tenant_id,
        'user_id' => User::create(['name' => 'Mgr', 'email' => 'mgr@test.local', 'password' => 'password'])->id,
        'role' => 'manager',
        'status' => 'active',
    ]);
    app(BillingActions::class)->approveRefund($refund, $manager);
    app(BillingActions::class)->payRefund($refund);

    // refund counted once: 128000 - 8000 = 120000. A refund
    // returns money to the customer; it never reopens the
    // invoice balance for a second collection (Phase 2C
    // corrective pass, item 2).
    expect($cashSession->fresh()->expectedCashMinor())->toBe(120000)
        ->and($invoice->fresh()->status)->toBe('partially_refunded')
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0)
        ->and($invoice->fresh()->paid_minor_cache)->toBe(20000);

    $closed = app(CashActions::class)->closeRegister($cashSession, 120000, cashManager($tenant, $branch));
    expect($closed->variance_minor)->toBe(0);
});

test('z-report summarises the business date', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);
    app(BillingActions::class)->recordPayment($branch, 'bkash', $invoice->total_minor, [$invoice->id => $invoice->total_minor], (string) Str::uuid());

    $report = app(CashActions::class)->zReport($branch->id, $invoice->business_date->toDateString(), cashManager($tenant, $branch));

    expect($report['invoices_issued'])->toBe(1)
        ->and($report['vat_minor'])->toBe(1400)
        ->and($report['net_total_minor'])->toBe(29400)
        ->and($report['payments_by_method']['bkash']['amount_minor'])->toBe(29400);
});

test('invoice numbers are sequential per branch per business date', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    $order1 = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $inv1 = app(BillingActions::class)->issueForOrder($order1);
    $order2 = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $inv2 = app(BillingActions::class)->issueForOrder($order2);

    expect($inv1->invoice_no)->toBe(1)
        ->and($inv2->invoice_no)->toBe(2);
});

test('payment idempotency returns the original payment', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);
    $key = (string) Str::uuid();

    $first = app(BillingActions::class)->recordPayment($branch, 'cash', 28000, [$invoice->id => 28000], $key);
    $second = app(BillingActions::class)->recordPayment($branch, 'cash', 28000, [$invoice->id => 28000], $key);

    expect($second->id)->toBe($first->id)
        ->and($invoice->fresh()->paid_minor_cache)->toBe(28000);
});
