<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\ModifierGroup;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * V1 release hardening (2026-12-22, after PR #39 review):
 * voided even-split recovery by exact residual reissuance, and
 * refunded-invoice immutability.
 */
function hardeningManager($tenant, $branch): TenantMembership
{
    return TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create(['name' => 'Hardening Manager', 'email' => 'hardening-'.Str::random(6).'@test.local', 'password' => 'password'])->id,
        'role' => 'manager',
        'status' => 'active',
        'branch_id' => $branch->id,
    ]);
}

function hardeningPay($branch, $invoice): void
{
    app(BillingActions::class)->recordPayment(
        $branch, 'cash', $invoice->total_minor,
        [$invoice->id => $invoice->total_minor], (string) Str::uuid(),
        null, $invoice->total_minor,
    );
}

test('voided even-split share is reissued exactly and the session settles and closes', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 2],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    serveAllItems($order);

    $billing = app(BillingActions::class);
    $invoices = $billing->splitEvenly($session, 3, discountBp: 1000);
    $originalTotal = array_sum(array_map(fn ($i) => $i->total_minor, $invoices));
    hardeningPay($branch, $invoices[0]);
    hardeningPay($branch, $invoices[1]);

    // Voiding the third share uncovers exactly its portion.
    $voided = $invoices[2];
    $billing->voidInvoice($voided, 'Guest left', hardeningManager($tenant, $branch));
    expect($session->fresh()->hasCompleteFinancialCoverage())->toBeFalse()
        ->and(fn () => app(TableSessionActions::class)->close($session->fresh(), null))
        ->toThrow(ValidationException::class, 'uninvoiced chargeable items');

    // Reissuance copies the voided share exactly: same
    // components and lines, no duplicated discount/service/VAT.
    $reissued = $billing->issueForSession($session->fresh());
    expect($reissued->id)->not->toBe($voided->id)
        ->and($reissued->subtotal_minor)->toBe($voided->subtotal_minor)
        ->and($reissued->discount_minor)->toBe($voided->discount_minor)
        ->and($reissued->service_charge_minor)->toBe($voided->service_charge_minor)
        ->and($reissued->vat_minor)->toBe($voided->vat_minor)
        ->and($reissued->total_minor)->toBe($voided->total_minor)
        ->and($reissued->lines->map(fn ($l) => [$l->order_item_id, $l->line_total_minor, $l->discount_minor, $l->vat_minor])->all())
        ->toBe($voided->lines->map(fn ($l) => [$l->order_item_id, $l->line_total_minor, $l->discount_minor, $l->vat_minor])->all())
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    // Non-voided invoices sum back to the original split total.
    $settledTotal = (int) Invoice::query()
        ->where('table_session_id', $session->id)
        ->where('status', '!=', 'voided')
        ->sum('total_minor');
    expect($settledTotal)->toBe($originalTotal);

    hardeningPay($branch, $reissued);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

test('residual after a voided share plus a new order bills once, coverage exact', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);

    $billing = app(BillingActions::class);
    $invoices = $billing->splitEvenly($session, 2);
    hardeningPay($branch, $invoices[0]);
    $billing->voidInvoice($invoices[1], 'Guest left', hardeningManager($tenant, $branch));

    // A new order arrives (P2 policy A): the voided share is
    // reissued exactly and the new item bills on a separate
    // invoice, atomically; combined subtotal is unchanged.
    $second = app(PlaceOrder::class)->execute($branch, [['product_id' => $kebab->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh());
    serveAllItems($second);

    $issued = $billing->issueForSessionInvoices($session->fresh());
    expect($issued)->toHaveCount(2)
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue()
        ->and($issued[0]->subtotal_minor)->toBe($invoices[1]->subtotal_minor)
        ->and($issued[0]->total_minor)->toBe($invoices[1]->total_minor)
        ->and($issued[1]->subtotal_minor)->toBe(38000)
        ->and($issued[0]->subtotal_minor + $issued[1]->subtotal_minor)->toBe($invoices[1]->subtotal_minor + 38000);

    hardeningPay($branch, $issued[0]);
    hardeningPay($branch, $issued[1]);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

test('fully refunded invoice cannot be voided and history is unchanged', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Refunded Guest', 'phone' => '+8801712345678']);
    $order = app(PlaceOrder::class)->execute(
        $branch, [['product_id' => $biryani->id, 'qty' => 3]], (string) Str::uuid(),
        $session, null, 'pos', 'dine_in', 'Refunded Guest', '+8801712345678', true, $customer,
    );
    serveAllItems($order);

    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($session);
    $payment = $billing->recordPayment(
        $branch, 'cash', $invoice->total_minor,
        [$invoice->id => $invoice->total_minor], (string) Str::uuid(),
        null, $invoice->total_minor,
    );
    expect(app(LoyaltyService::class)->balance($customer))->toBeGreaterThan(0);

    $manager = hardeningManager($tenant, $branch);
    $refund = $billing->requestRefund($manager, $payment, $invoice, $invoice->total_minor, 'guest_complaint', (string) Str::uuid());
    $billing->approveRefund($refund, $manager);
    $billing->payRefund($manager, $refund);

    $invoice = $invoice->fresh();
    expect($invoice->status)->toBe('refunded')
        ->and($invoice->paid_minor_cache)->toBe(0);

    $snapshot = [
        'status' => $invoice->status,
        'total' => $invoice->total_minor,
        'paid_cache' => $invoice->paid_minor_cache,
        'balance_cache' => $invoice->balance_minor_cache,
        'version' => $invoice->version,
        'allocations' => $invoice->allocations()->orderBy('id')->get(['id', 'payment_id', 'amount_minor'])->toArray(),
        'refunds' => $invoice->refunds()->orderBy('id')->get(['id', 'payment_id', 'amount_minor', 'status'])->toArray(),
        'loyalty_rows' => LoyaltyTransaction::query()->where('customer_id', $customer->id)->count(),
        'loyalty_balance' => app(LoyaltyService::class)->balance($customer),
        'payment_amount' => $payment->fresh()->amount_minor,
    ];

    expect(fn () => $billing->voidInvoice($invoice, 'Erase history', $manager))
        ->toThrow(ValidationException::class, 'payment or refund history');

    $after = $invoice->fresh();
    expect([
        'status' => $after->status,
        'total' => $after->total_minor,
        'paid_cache' => $after->paid_minor_cache,
        'balance_cache' => $after->balance_minor_cache,
        'version' => $after->version,
        'allocations' => $after->allocations()->orderBy('id')->get(['id', 'payment_id', 'amount_minor'])->toArray(),
        'refunds' => $after->refunds()->orderBy('id')->get(['id', 'payment_id', 'amount_minor', 'status'])->toArray(),
        'loyalty_rows' => LoyaltyTransaction::query()->where('customer_id', $customer->id)->count(),
        'loyalty_balance' => app(LoyaltyService::class)->balance($customer),
        'payment_amount' => $payment->fresh()->amount_minor,
    ])->toBe($snapshot);
});

test('invoice with a requested refund or partial allocation history cannot be voided', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);

    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($session);
    $payment = $billing->recordPayment($branch, 'cash', 10000, [$invoice->id => 10000], (string) Str::uuid(), null, 10000);
    $manager = hardeningManager($tenant, $branch);
    $refund = $billing->requestRefund($manager, $payment, $invoice, 10000, 'guest_complaint', (string) Str::uuid());
    $billing->approveRefund($refund, $manager);
    $billing->payRefund($manager, $refund);

    // Paid cache is back to zero, but allocation + refund
    // history exists: void must still be rejected.
    expect($invoice->fresh()->paid_minor_cache)->toBe(0)
        ->and(fn () => $billing->voidInvoice($invoice->fresh(), 'Erase', $manager))
        ->toThrow(ValidationException::class, 'payment or refund history')
        ->and($invoice->fresh()->status)->not->toBe('voided');
});

test('qr order item is linked through invoice lines to its dining session', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $group = ModifierGroup::create(['tenant_id' => $tenant->id, 'product_id' => $biryani->id, 'name_en' => 'Extras', 'name_bn' => 'অতিরিক্ত', 'max_select' => 2]);
    $egg = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'Extra egg', 'name_bn' => 'ডিম', 'price_delta_minor' => 3000]);

    // Guest QR order on the dining session, with modifier.
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1, 'modifiers' => [$egg->id]],
    ], (string) Str::uuid(), $session, null, 'qr');
    serveAllItems($order);
    $orderItem = $order->items->firstOrFail();
    expect($order->table_session_id)->toBe($session->id)
        ->and($orderItem->line_total_minor)->toBe(31000);

    $invoice = app(BillingActions::class)->issueForOrder($order);
    $line = $invoice->lines->firstOrFail();
    expect($invoice->table_session_id)->toBe($session->id)
        ->and($invoice->order_id)->toBe($order->id)
        ->and($line->order_item_id)->toBe($orderItem->id)
        ->and($line->line_total_minor)->toBe(31000)
        ->and($line->modifiers_snapshot[0]['name_en'])->toBe('Extra egg')
        ->and($line->modifiers_snapshot[0]['price_delta_minor'])->toBe(3000)
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    hardeningPay($branch, $invoice);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});
