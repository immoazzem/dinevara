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
 * - First earn is once per invoice (partial unique index);
 *   resettlement with more collected cash tops up by delta
 *   ('earn_adjustment') at the snapshotted rate, replay-safe.
 * - Points attach to the invoice's explicit loyalty customer
 *   (shared tables never attribute points arbitrarily).
 * - Paid refunds reconcile earn to a net-spend target and
 *   restore redeemed points proportionally to the refunded
 *   share (independent mechanisms); a full refund reverses
 *   everything. Earn reversal may take a balance negative when
 *   points were already spent — the customer re-earns before
 *   redeeming again.
 * - Earn base is net collected money (allocations minus paid
 *   refunds) once the invoice is settled, floored to whole
 *   ৳100s — sequence-independent net-spend policy (QA round 5,
 *   reconciled on every later refund in round 6 at the award
 *   rate snapshotted on the earn row; net ৳99 keeps no point).
 * - Lock order everywhere: invoice rows in ID order, then
 *   customer rows in ID order, then journal/cache mutations —
 *   so loyalty_points_cache always equals the ledger SUM even
 *   when different invoices of one customer settle at once.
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
        // Each setting read once (QA round 7 sibling sweep).
        $redeemPoints = $this->redeemPoints();
        $blocks = intdiv($points, $redeemPoints);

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
        $redeemPoints = $this->redeemPoints();
        if ($requestedPoints < $redeemPoints || $value < 1 || $discountRoomMinor < $value) {
            return ['points' => 0, 'discount' => 0];
        }

        $blocks = min(
            intdiv($requestedPoints, $redeemPoints),
            intdiv($discountRoomMinor, $value),
        );

        return [
            'points' => $blocks * $redeemPoints,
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
        $redeemPoints = $this->redeemPoints();
        if ($points < $redeemPoints) {
            throw ValidationException::withMessages(['loyalty_points' => 'At least '.$redeemPoints.' points are needed to redeem.']);
        }
        $blocks = intdiv($points, $redeemPoints);
        $spend = $blocks * $redeemPoints;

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

    /**
     * Award points for a settled invoice to the cumulative
     * collected-cash target (first earn DB-unique; resettlement
     * after credit/write-off reversal or refund tops up by delta).
     * Lock order (QA round 3): invoice row, then customer row,
     * then journal/cache — the customer lock serializes cache
     * writes across different invoices of one customer so
     * loyalty_points_cache always equals the ledger SUM.
     */
    public function earnForPaidInvoice(Invoice $invoice): void
    {
        try {
            DB::transaction(function () use ($invoice) {
                $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
                $customer = $lockedInvoice->loyaltyCustomer();
                // Net-spend policy (QA round 5 P2): earn is on
                // net collected money (allocations minus paid
                // refunds = paid_minor_cache) once nothing is
                // collectible, whatever the status label. Pay
                // 400, refund 400, collect 600 and pay 1000,
                // refund 400 both net 600 and earn identically;
                // the old status gate earned only in the second
                // sequence.
                if ($customer === null || $lockedInvoice->balance_minor_cache > 0 || $lockedInvoice->status === 'voided') {
                    return;
                }
                // Pin attribution at earn time (QA round 4 P1-4)
                // so a later session-membership change can never
                // re-resolve this invoice to another/no customer.
                if ($lockedInvoice->loyalty_customer_id === null) {
                    $lockedInvoice->forceFill(['loyalty_customer_id' => $customer->id])->save();
                }
                $lockedCustomer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                $earnRow = LoyaltyTransaction::query()
                    ->where('invoice_id', $lockedInvoice->id)
                    ->where('reason', 'earn')
                    ->lockForUpdate()
                    ->first();
                // Read the award rate ONCE (QA round 7): the
                // same value computes the points and is
                // snapshotted on the earn row, so a concurrent
                // settings change between two reads can never
                // leave points granted at one rate reconciled
                // later at another. On resettlement the
                // snapshotted rate governs the whole invoice:
                // a later settings change never reprices it.
                $awardRate = $earnRow === null || $earnRow->award_rate_snapshot === null
                    ? $this->pointsPer100()
                    : (int) $earnRow->award_rate_snapshot;
                // Cumulative collected-cash target. A settled
                // invoice can reopen (credit/write-off reversal,
                // refund) and resettle with more cash collected;
                // earn reconciles to the target by delta instead
                // of stopping at the first earn. Net earn so far
                // is earn + adjustments + earn reversals.
                $target = intdiv($lockedInvoice->paid_minor_cache, 10000) * $awardRate;
                $netEarned = (int) LoyaltyTransaction::query()
                    ->where('invoice_id', $lockedInvoice->id)
                    ->whereIn('reason', ['earn', 'earn_adjustment', 'earn_reversal'])
                    ->sum('points_delta');
                $delta = $target - $netEarned;
                if ($delta > 0) {
                    LoyaltyTransaction::create([
                        'tenant_id' => $lockedInvoice->tenant_id,
                        'customer_id' => $lockedCustomer->id,
                        'order_id' => $lockedInvoice->order_id,
                        'invoice_id' => $lockedInvoice->id,
                        'points_delta' => $delta,
                        // Snapshot the award rate so later refund
                        // reconciliation recomputes the net-spend
                        // target under the rate actually granted,
                        // even if settings change in between.
                        'award_rate_snapshot' => $awardRate,
                        // First earn keeps the unique-indexed
                        // 'earn' reason; resettlement top-ups are
                        // adjustments so replay stays a no-op.
                        'reason' => $earnRow === null ? 'earn' : 'earn_adjustment',
                    ]);
                }
                // Always refresh the cache under the lock: a
                // concurrent writer may have left it stale.
                $lockedCustomer->forceFill(['loyalty_points_cache' => $this->balance($lockedCustomer)])->save();
            });
        } catch (QueryException) {
            // The partial unique index rejected a concurrent earn;
            // the winning transaction already credited the points.
        }
    }

    /**
     * Reverse loyalty effects of paid refunds on an invoice:
     * earned points are reconciled down to the net-spend target
     * (whole ৳100s of net collected money at the snapshotted
     * award rate) and redeemed points are restored proportional
     * to the cumulative refunded share. Idempotent across
     * partial refunds because targets are recomputed from
     * cumulative totals.
     */
    public function reverseForRefund(Invoice $invoice, Refund $refund): void
    {
        // Lock order (QA round 3): invoice row, then customer
        // row, then target computation + journal/cache. Targets
        // and the cache are computed only under the customer
        // lock, so simultaneous refunds on different invoices of
        // one customer serialize and the cache equals the ledger.
        DB::transaction(function () use ($invoice, $refund) {
            $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($lockedInvoice->total_minor < 1) {
                return;
            }
            $customer = $lockedInvoice->loyaltyCustomer();
            if ($customer === null) {
                // Reverse against the actual journal owner: earn/
                // redeem rows name who holds the points even if
                // session membership changed since payment.
                $ownerId = LoyaltyTransaction::query()
                    ->where('invoice_id', $lockedInvoice->id)
                    ->whereIn('reason', ['earn', 'redeem'])
                    ->orderBy('id')->value('customer_id');
                $customer = $ownerId ? Customer::query()->find($ownerId) : null;
            }
            if ($customer === null) {
                return;
            }
            $lockedCustomer = Customer::query()->lockForUpdate()->findOrFail($customer->id);

            $refundedTotal = (int) $lockedInvoice->refunds()->where('status', 'paid')->sum('amount_minor');
            if ($refundedTotal < 1) {
                return;
            }

            $earnRow = LoyaltyTransaction::query()
                ->where('invoice_id', $lockedInvoice->id)->where('reason', 'earn')->first();
            $earned = (int) LoyaltyTransaction::query()
                ->where('invoice_id', $lockedInvoice->id)
                ->whereIn('reason', ['earn', 'earn_adjustment'])
                ->sum('points_delta');
            $redeemed = -(int) LoyaltyTransaction::query()
                ->where('invoice_id', $lockedInvoice->id)->where('reason', 'redeem')->sum('points_delta');

            // Net-spend target (QA round 6 P2): points retained
            // must equal whole ৳100s of money the house actually
            // keeps (paid cache = allocations − paid refunds),
            // at the award rate snapshotted on the earn row.
            // The old cumulative-refunds/invoice-total share
            // double-counted refunds that happened before the
            // earn: pay 400, refund 400, collect 600 (earn 6),
            // refund 100 left 3 instead of 5 for net 500.
            // Threshold policy: net ৳99 keeps no point.
            // Legacy limitation: earn rows written before the
            // award-rate snapshot migration (000024) have a
            // null snapshot and their original rate is
            // unknowable, so reconciliation falls back to the
            // CURRENT rate. Exact only if the rate never
            // changed since those points were earned; rows
            // earned after the migration always snapshot.
            $rate = $earnRow === null || $earnRow->award_rate_snapshot === null ? $this->pointsPer100() : (int) $earnRow->award_rate_snapshot;
            $targetRetained = min($earned, intdiv($lockedInvoice->paid_minor_cache, 10000) * $rate);
            $targetEarnReversal = max(0, $earned - $targetRetained);
            $alreadyReversed = -(int) LoyaltyTransaction::query()
                ->where('invoice_id', $lockedInvoice->id)->where('reason', 'earn_reversal')->sum('points_delta');

            $targetRestore = intdiv($redeemed * $refundedTotal, $lockedInvoice->total_minor);
            $alreadyRestored = (int) LoyaltyTransaction::query()
                ->where('invoice_id', $lockedInvoice->id)->where('reason', 'refund_restore')->sum('points_delta');

            $earnDelta = $targetEarnReversal - $alreadyReversed;
            $restoreDelta = $targetRestore - $alreadyRestored;

            if ($earnDelta > 0) {
                LoyaltyTransaction::create([
                    'tenant_id' => $lockedInvoice->tenant_id,
                    'customer_id' => $lockedCustomer->id,
                    'order_id' => $lockedInvoice->order_id,
                    'invoice_id' => $lockedInvoice->id,
                    'refund_id' => $refund->id,
                    'points_delta' => -$earnDelta,
                    'reason' => 'earn_reversal',
                ]);
            }
            if ($restoreDelta > 0) {
                LoyaltyTransaction::create([
                    'tenant_id' => $lockedInvoice->tenant_id,
                    'customer_id' => $lockedCustomer->id,
                    'order_id' => $lockedInvoice->order_id,
                    'invoice_id' => $lockedInvoice->id,
                    'refund_id' => $refund->id,
                    'points_delta' => $restoreDelta,
                    'reason' => 'refund_restore',
                ]);
            }
            // Always refresh under the lock, even when this refund
            // added no journal rows, so the cache cannot stay
            // stale from a concurrent writer.
            $lockedCustomer->forceFill(['loyalty_points_cache' => $this->balance($lockedCustomer)])->save();
        });
    }

    /** Return redeemed points when an invoice is voided. */
    public function refundForVoidedInvoice(Invoice $invoice): void
    {
        // Lock order: invoice row, then customer rows in ID
        // order, then journal/cache (QA round 3).
        DB::transaction(function () use ($invoice) {
            $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $redeemed = LoyaltyTransaction::query()
                ->where('invoice_id', $lockedInvoice->id)
                ->where('reason', 'redeem')
                ->get();
            if ($redeemed->isEmpty()) {
                return;
            }
            $customers = [];
            foreach ($redeemed->pluck('customer_id')->unique()->sort()->values() as $customerId) {
                $customers[$customerId] = Customer::query()->lockForUpdate()->find($customerId);
            }
            $already = LoyaltyTransaction::query()
                ->where('invoice_id', $lockedInvoice->id)
                ->where('reason', 'void_refund')
                ->exists();
            if ($already) {
                return;
            }
            foreach ($redeemed as $tx) {
                LoyaltyTransaction::create([
                    'tenant_id' => $lockedInvoice->tenant_id,
                    'customer_id' => $tx->customer_id,
                    'order_id' => $tx->order_id,
                    'invoice_id' => $lockedInvoice->id,
                    'points_delta' => -$tx->points_delta,
                    'reason' => 'void_refund',
                ]);
            }
            foreach ($customers as $customer) {
                $customer?->forceFill(['loyalty_points_cache' => $this->balance($customer)])->save();
            }
        });
    }
}
