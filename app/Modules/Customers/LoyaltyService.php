<?php

namespace App\Modules\Customers;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loyalty points (P2C-04). Default rules from spec §21.2 —
 * 1 point per ৳100 spent, 100 points = ৳50 — owner-configurable
 * through tenant settings. Points are earned when an invoice is
 * fully paid (once per invoice), redeemed as a discount at
 * invoice issue, and returned if that invoice is voided.
 */
class LoyaltyService
{
    public function __construct(private TenantSettings $settings) {}

    public function pointsPer100(): int
    {
        return max(0, (int) $this->settings->get('loyalty_points_per_100', 1));
    }

    public function redeemPoints(): int
    {
        return max(1, (int) $this->settings->get('loyalty_redeem_points', 100));
    }

    public function redeemValueMinor(): int
    {
        return max(0, (int) $this->settings->get('loyalty_redeem_value_minor', 5000));
    }

    /** Discount value of redeeming $points (whole redeem blocks only). */
    public function discountFor(int $points): int
    {
        $blocks = intdiv($points, $this->redeemPoints());

        return $blocks * $this->redeemValueMinor();
    }

    public function balance(Customer $customer): int
    {
        return (int) LoyaltyTransaction::query()->where('customer_id', $customer->id)->sum('points_delta');
    }

    /**
     * Reserve a redemption at invoice issue: validates the
     * balance, writes the negative transaction and returns the
     * discount in minor units. Runs inside the billing
     * transaction so points and invoice commit together.
     */
    public function redeem(Customer $customer, Invoice $invoice, int $points): int
    {
        if ($points < $this->redeemPoints()) {
            throw ValidationException::withMessages(['loyalty_points' => 'At least '.$this->redeemPoints().' points are needed to redeem.']);
        }
        $blocks = intdiv($points, $this->redeemPoints());
        $spend = $blocks * $this->redeemPoints();

        $locked = Customer::query()->lockForUpdate()->findOrFail($customer->id);
        if ($this->balance($locked) < $spend) {
            throw ValidationException::withMessages(['loyalty_points' => 'Not enough loyalty points.']);
        }

        LoyaltyTransaction::create([
            'tenant_id' => $locked->tenant_id,
            'customer_id' => $locked->id,
            'order_id' => $invoice->order_id,
            'invoice_id' => $invoice->id,
            'points_delta' => -$spend,
            'reason' => 'redeem',
        ]);
        $locked->forceFill(['loyalty_points_cache' => $this->balance($locked)])->save();

        return $blocks * $this->redeemValueMinor();
    }

    /** Award points for a fully paid invoice, once. */
    public function earnForPaidInvoice(Invoice $invoice): void
    {
        $customer = $invoice->customer();
        if ($customer === null || $invoice->balance_minor_cache > 0 || ! in_array($invoice->status, ['issued', 'paid'], true)) {
            return;
        }
        $points = intdiv($invoice->total_minor, 10000) * $this->pointsPer100();
        if ($points < 1) {
            return;
        }

        DB::transaction(function () use ($invoice, $customer, $points) {
            $already = LoyaltyTransaction::query()
                ->where('invoice_id', $invoice->id)
                ->where('reason', 'earn')
                ->lockForUpdate()
                ->exists();
            if ($already) {
                return;
            }
            LoyaltyTransaction::create([
                'tenant_id' => $invoice->tenant_id,
                'customer_id' => $customer->id,
                'order_id' => $invoice->order_id,
                'invoice_id' => $invoice->id,
                'points_delta' => $points,
                'reason' => 'earn',
            ]);
            $customer->forceFill(['loyalty_points_cache' => $this->balance($customer)])->save();
        });
    }

    /** Return redeemed points when an invoice is voided. */
    public function refundForVoidedInvoice(Invoice $invoice): void
    {
        $redeemed = LoyaltyTransaction::query()
            ->where('invoice_id', $invoice->id)
            ->where('reason', 'redeem')
            ->get();
        foreach ($redeemed as $tx) {
            $already = LoyaltyTransaction::query()
                ->where('invoice_id', $invoice->id)
                ->where('reason', 'void_refund')
                ->exists();
            if ($already) {
                return;
            }
            LoyaltyTransaction::create([
                'tenant_id' => $invoice->tenant_id,
                'customer_id' => $tx->customer_id,
                'order_id' => $tx->order_id,
                'invoice_id' => $invoice->id,
                'points_delta' => -$tx->points_delta,
                'reason' => 'void_refund',
            ]);
            $customer = Customer::find($tx->customer_id);
            $customer?->forceFill(['loyalty_points_cache' => $this->balance($customer)])->save();
        }
    }
}
