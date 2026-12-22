<?php

namespace App\Modules\Customers;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Refund;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loyalty points (P2C-04, corrective pass). Default rules from
 * spec §21.2 — 1 point per ৳100 spent, 100 points = ৳50 —
 * owner-configurable through tenant settings.
 *
 * Integrity rules:
 * - Redemption spends only whole blocks whose value the bill can
 *   actually absorb after other discounts; unabsorbed points stay
 *   in the customer's balance.
 * - Earn is once per invoice, enforced by a partial unique index.
 * - Points attach to the invoice's explicit loyalty customer
 *   (shared tables never attribute points arbitrarily).
 * - Paid refunds reverse earn and restore redeemed points
 *   proportionally to the refunded share; a full refund reverses
 *   everything. Earn reversal may take a balance negative when
 *   points were already spent — the customer re-earns before
 *   redeeming again.
 * - Earn base is the invoice total actually paid (post-discount,
 *   including service/VAT/delivery), floored to whole ৳100s.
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

    /**
     * Plan a redemption against the discount room left on a bill:
     * spend only the blocks fully absorbed by the room, so a
     * customer never loses points for discount they did not get.
     *
     * @return array{points: int, discount: int}
     */
    public function planRedemption(int $requestedPoints, int $discountRoomMinor): array
    {
        $value = $this->redeemValueMinor();
        if ($requestedPoints < $this->redeemPoints() || $value < 1 || $discountRoomMinor < $value) {
            return ['points' => 0, 'discount' => 0];
        }

        $blocks = min(
            intdiv($requestedPoints, $this->redeemPoints()),
            intdiv($discountRoomMinor, $value),
        );

        return [
            'points' => $blocks * $this->redeemPoints(),
            'discount' => $blocks * $value,
        ];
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

    /** Award points for a fully paid invoice, once (DB-enforced). */
    public function earnForPaidInvoice(Invoice $invoice): void
    {
        $customer = $invoice->loyaltyCustomer();
        if ($customer === null || $invoice->balance_minor_cache > 0 || ! in_array($invoice->status, ['issued', 'paid'], true)) {
            return;
        }
        $points = intdiv($invoice->total_minor, 10000) * $this->pointsPer100();
        if ($points < 1) {
            return;
        }

        try {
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
        } catch (QueryException) {
            // The partial unique index rejected a concurrent earn;
            // the winning transaction already credited the points.
        }
    }

    /**
     * Reverse loyalty effects of paid refunds on an invoice:
     * earned points are clawed back and redeemed points restored,
     * each proportional to the cumulative refunded share of the
     * invoice total. Idempotent across partial refunds because
     * targets are recomputed from cumulative totals.
     */
    public function reverseForRefund(Invoice $invoice, Refund $refund): void
    {
        if ($invoice->total_minor < 1) {
            return;
        }

        $customer = $invoice->loyaltyCustomer();
        if ($customer === null) {
            return;
        }

        $refundedTotal = (int) $invoice->refunds()->where('status', 'paid')->sum('amount_minor');
        if ($refundedTotal < 1) {
            return;
        }

        $earned = (int) LoyaltyTransaction::query()
            ->where('invoice_id', $invoice->id)->where('reason', 'earn')->sum('points_delta');
        $redeemed = -(int) LoyaltyTransaction::query()
            ->where('invoice_id', $invoice->id)->where('reason', 'redeem')->sum('points_delta');

        $targetEarnReversal = intdiv($earned * $refundedTotal, $invoice->total_minor);
        $alreadyReversed = -(int) LoyaltyTransaction::query()
            ->where('invoice_id', $invoice->id)->where('reason', 'earn_reversal')->sum('points_delta');

        $targetRestore = intdiv($redeemed * $refundedTotal, $invoice->total_minor);
        $alreadyRestored = (int) LoyaltyTransaction::query()
            ->where('invoice_id', $invoice->id)->where('reason', 'refund_restore')->sum('points_delta');

        $earnDelta = $targetEarnReversal - $alreadyReversed;
        $restoreDelta = $targetRestore - $alreadyRestored;

        if ($earnDelta < 1 && $restoreDelta < 1) {
            return;
        }

        DB::transaction(function () use ($invoice, $refund, $customer, $earnDelta, $restoreDelta) {
            if ($earnDelta > 0) {
                LoyaltyTransaction::create([
                    'tenant_id' => $invoice->tenant_id,
                    'customer_id' => $customer->id,
                    'order_id' => $invoice->order_id,
                    'invoice_id' => $invoice->id,
                    'refund_id' => $refund->id,
                    'points_delta' => -$earnDelta,
                    'reason' => 'earn_reversal',
                ]);
            }
            if ($restoreDelta > 0) {
                LoyaltyTransaction::create([
                    'tenant_id' => $invoice->tenant_id,
                    'customer_id' => $customer->id,
                    'order_id' => $invoice->order_id,
                    'invoice_id' => $invoice->id,
                    'refund_id' => $refund->id,
                    'points_delta' => $restoreDelta,
                    'reason' => 'refund_restore',
                ]);
            }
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
