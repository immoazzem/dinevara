<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;

/**
 * QA round 7 bounded (2026-12-24): collectCashForOrder
 * same-key concurrent retry (race in Ordering
 * ConcurrencyTest) and loyalty award-rate read-once.
 */
test('loyalty earn reads award rate once so points and snapshot agree under concurrent settings change', function () {
    [$tenant, $branch] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    app(TenantContext::class)->setBranch($branch);
    $item1000 = qa4Product($tenant, 'Rate Thousand', 100000);
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Rate', 'phone' => '01744444444']);
    $order = qa5OnlineOrder($branch, $item1000, customer: $customer);
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForOrder($order);

    // Pay without earn interference: card payment still earns via
    // recordPayment with the real settings (rate 1) — instead pay
    // partially, then settle manually below. Simpler: mark paid
    // cache through a payment, delete its earn row, re-earn with
    // a settings stub whose rate changes between reads.
    qa4PayAmount($branch, $invoice, 100000);
    LoyaltyTransaction::query()->where('invoice_id', $invoice->id)->where('reason', 'earn')->delete();
    $customer->forceFill(['loyalty_points_cache' => 0])->save();

    $settings = new class(app(TenantContext::class)) extends TenantSettings
    {
        public int $reads = 0;

        public function get(string $key, mixed $default = null): mixed
        {
            if ($key === 'loyalty_points_per_100') {
                $this->reads++;

                // First read 2, every later read 5: a concurrent
                // settings change landing between the two reads
                // earnForPaidInvoice used to make.
                return $this->reads === 1 ? 2 : 5;
            }

            return parent::get($key, $default);
        }
    };
    (new LoyaltyService($settings))->earnForPaidInvoice($invoice->fresh());

    $earn = LoyaltyTransaction::query()->where('invoice_id', $invoice->id)->where('reason', 'earn')->firstOrFail();
    // Points computed at rate 2 (10 x 2) must snapshot rate 2,
    // not the changed rate 5.
    expect($earn->points_delta)->toBe(20)
        ->and($earn->award_rate_snapshot)->toBe(2)
        ->and($settings->reads)->toBe(1);

    // Subsequent refund reconciles at the ORIGINAL rate 2:
    // refund 500 -> net 500 -> retained 5 x 2 = 10 points.
    qa4Refund($tenant, $branch, $invoice, 50000);
    expect((int) LoyaltyTransaction::query()->where('customer_id', $customer->id)->sum('points_delta'))->toBe(10)
        ->and($customer->fresh()->loyalty_points_cache)->toBe(10);
});

test('legacy earn row with null award rate snapshot falls back to current rate on refund', function () {
    [$tenant, $branch] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    app(TenantContext::class)->setBranch($branch);
    $item1000 = qa4Product($tenant, 'Legacy Thousand', 100000);
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Legacy', 'phone' => '01755555555']);
    $order = qa5OnlineOrder($branch, $item1000, customer: $customer);
    $invoice = app(BillingActions::class)->issueForOrder($order);
    qa4PayAmount($branch, $invoice, 100000);

    // Simulate a pre-migration earn row: no snapshot. The
    // original rate is unknowable, so refund reconciliation
    // falls back to the CURRENT configured rate (documented
    // limitation); with the default rate 1 unchanged, retained
    // points stay exact.
    LoyaltyTransaction::query()->where('invoice_id', $invoice->id)->where('reason', 'earn')
        ->update(['award_rate_snapshot' => null]);
    qa4Refund($tenant, $branch, $invoice, 50000);
    expect((int) LoyaltyTransaction::query()->where('customer_id', $customer->id)->sum('points_delta'))->toBe(5)
        ->and($customer->fresh()->loyalty_points_cache)->toBe(5);
});
