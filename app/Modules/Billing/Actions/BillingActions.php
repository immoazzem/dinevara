<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Models\CashRegisterSession;
use App\Modules\Billing\Models\CreditLedgerEntry;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Billing\Models\OutstandingFollowup;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Models\PaymentAllocation;
use App\Modules\Billing\Models\Refund;
use App\Modules\Billing\Services\BillingSettings;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\Models\TenantSetting;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\OutboxRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Billing engine (spec 8.4/8.5/9): invoices from billable order lines,
 * VAT/service/discount math in integer paisa, split strategies, payment
 * allocations validated transactionally, refunds by reversal.
 */
class BillingActions
{
    use CreditOutstandingActions;
    use MultiTenderActions;

    public function __construct(
        private readonly BillingSettings $settings,
        private readonly OutboxRecorder $outbox,
    ) {}

    /**
     * Issue invoice(s) for all billable (non-voided, not yet
     * invoiced) lines of a table session. Normally one invoice;
     * the mixed historical case (P2 policy A) issues the exact
     * reissue plus a separate new-items invoice. Returns the
     * last invoice issued — callers that must show every invoice
     * (POS) use issueForSessionInvoices().
     */
    public function issueForSession(TableSession $session, ?int $discountBp = null, ?int $discountMinor = null, ?string $customerLabel = null, int $loyaltyPoints = 0, ?Customer $loyaltyCustomer = null): Invoice
    {
        $invoices = $this->issueForSessionInvoices($session, $discountBp, $discountMinor, $customerLabel, $loyaltyPoints, $loyaltyCustomer);

        return $invoices[array_key_last($invoices)];
    }

    /**
     * @return array<int, Invoice> every invoice issued, in order
     */
    public function issueForSessionInvoices(TableSession $session, ?int $discountBp = null, ?int $discountMinor = null, ?string $customerLabel = null, int $loyaltyPoints = 0, ?Customer $loyaltyCustomer = null): array
    {
        return DB::transaction(function () use ($session, $discountBp, $discountMinor, $customerLabel, $loyaltyPoints, $loyaltyCustomer) {
            $items = $this->lockedBillableItemsForSession($session);
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['session' => 'No billable items on this session.']);
            }

            $loyaltyCustomer = $this->resolveSessionLoyaltyCustomer($session, $loyaltyPoints, $loyaltyCustomer);
            $branch = $session->branch()->firstOrFail();

            // Historical partition (v1 hardening + P2 policy A):
            // residual that exactly matches voided invoice(s) is
            // reissued as an exact copy — discount/service/VAT
            // never duplicated or shifted by allocation rounding
            // — and any truly new items are billed on a separate
            // invoice under normal rules, atomically in this
            // transaction. Session/item locks held above make a
            // retry or double-submit see no billable residual, so
            // issuance cannot duplicate.
            $historical = $this->issueWithHistoricalPartition($branch, $items, $session, null, $customerLabel, $discountBp, $discountMinor, $loyaltyPoints, $loyaltyCustomer, 0);
            if ($historical !== null) {
                $this->refreshOrderCaches($historical);

                return $historical;
            }
            $this->guardUnmatchedHistoricalDiscount($items, $session, null, $discountBp, $discountMinor, $loyaltyPoints);
            $invoice = $this->issueInvoice($branch, $items, $discountBp, $discountMinor, $session, null, $customerLabel, 0, $loyaltyPoints, $loyaltyCustomer);
            $this->supersedeVoidedHistory($items, $session, null, $invoice);
            $this->refreshOrderCaches([$invoice]);

            return [$invoice];
        });
    }

    /**
     * Pin session-bill loyalty to one explicit customer. With a
     * single customer across the session's orders that customer
     * is unambiguous; with several, staff must choose who is
     * redeeming — points never land on an arbitrary guest.
     */
    private function resolveSessionLoyaltyCustomer(TableSession $session, int $loyaltyPoints, ?Customer $explicit): ?Customer
    {
        if ($explicit !== null) {
            if ($explicit->tenant_id !== $session->tenant_id) {
                throw ValidationException::withMessages(['loyalty_points' => 'Customer belongs to another restaurant.']);
            }

            return $explicit;
        }

        $customerIds = Order::query()
            ->where('table_session_id', $session->id)
            ->whereNotNull('customer_id')
            ->distinct()
            ->pluck('customer_id');

        if ($customerIds->count() === 1) {
            return Customer::query()->find($customerIds->first());
        }
        if ($customerIds->count() > 1 && $loyaltyPoints > 0) {
            throw ValidationException::withMessages(['loyalty_points' => 'Several customers share this table. Select which customer is redeeming points.']);
        }

        return null;
    }

    /**
     * Issue invoice(s) for a single order (takeaway / counter
     * sale). Returns the last invoice issued; see
     * issueForOrderInvoices() for the mixed historical case.
     */
    public function issueForOrder(Order $order, ?int $discountBp = null, ?int $discountMinor = null, ?string $customerLabel = null, int $loyaltyPoints = 0): Invoice
    {
        $invoices = $this->issueForOrderInvoices($order, $discountBp, $discountMinor, $customerLabel, $loyaltyPoints);

        return $invoices[array_key_last($invoices)];
    }

    /**
     * @return array<int, Invoice> every invoice issued, in order
     */
    public function issueForOrderInvoices(Order $order, ?int $discountBp = null, ?int $discountMinor = null, ?string $customerLabel = null, int $loyaltyPoints = 0): array
    {
        return DB::transaction(function () use ($order, $discountBp, $discountMinor, $customerLabel, $loyaltyPoints) {
            // Lock order (v1 hardening): dining orders lock their
            // table session BEFORE the order and item rows — the
            // same order TableSessionActions::close, PlaceOrder,
            // session invoicing and voidInvoice use — so closure
            // and single-order invoicing serialize instead of
            // deadlocking or stranding uncovered items. Takeaway
            // and online orders have no session and skip this lock.
            $sessionId = Order::query()->whereKey($order->id)->value('table_session_id');
            $session = null;
            if ($sessionId !== null) {
                $session = TableSession::query()->lockForUpdate()->findOrFail($sessionId);
            }
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ((int) ($lockedOrder->table_session_id ?? 0) !== (int) ($sessionId ?? 0)) {
                throw ValidationException::withMessages(['order' => 'Order moved to another table session; please retry.']);
            }
            // A cancelled order is never billable (QA round 3,
            // BLOCKER A): cancellation leaves item rows intact, so
            // without this guard a genuinely cancelled takeaway or
            // dining order reached ordinary residual issuance.
            // Checked under the order lock so a concurrent
            // cancellation serializes against issuance.
            if ($lockedOrder->order_status === 'cancelled') {
                throw ValidationException::withMessages(['order' => 'A cancelled order cannot be billed.']);
            }
            $items = $this->residualBillableItems(
                $lockedOrder->items()->whereNull('voided_at')->orderBy('id')->lockForUpdate()->get()
            );
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['order' => 'No billable items on this order.']);
            }

            $branch = $lockedOrder->branch()->firstOrFail();
            $historical = $this->issueWithHistoricalPartition($branch, $items, $session, $lockedOrder, $customerLabel, $discountBp, $discountMinor, $loyaltyPoints, $lockedOrder->customer()->first(), (int) $lockedOrder->delivery_fee_minor);
            if ($historical !== null) {
                $this->refreshOrderCaches($historical);

                return $historical;
            }
            $this->guardUnmatchedHistoricalDiscount($items, $session, $lockedOrder, $discountBp, $discountMinor, $loyaltyPoints);
            $invoice = $this->issueInvoice($branch, $items, $discountBp, $discountMinor, $session, $lockedOrder, $customerLabel, (int) $lockedOrder->delivery_fee_minor, $loyaltyPoints, $lockedOrder->customer()->first());
            $this->supersedeVoidedHistory($items, $session, $lockedOrder, $invoice);
            $this->refreshOrderCaches([$invoice]);

            return [$invoice];
        });
    }

    /**
     * Split a session bill evenly into N invoices. The billable total is
     * computed once (with discount/service/VAT), then split with
     * deterministic remainder paisa to the first shares.
     *
     * @return array<int, Invoice>
     */
    public function splitEvenly(TableSession $session, int $parts, ?int $discountBp = null, ?int $discountMinor = null): array
    {
        if ($parts < 2) {
            throw ValidationException::withMessages(['parts' => 'Split needs at least 2 parts.']);
        }

        return DB::transaction(function () use ($session, $parts, $discountBp, $discountMinor) {
            $items = $this->lockedBillableItemsForSession($session);
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['session' => 'No billable items on this session.']);
            }

            $this->guardSplitHistorical($items, $session, $discountBp, $discountMinor);
            $branch = $session->branch()->firstOrFail();
            $totals = $this->computeTotals($items, $discountBp, $discountMinor);
            $totals['loyalty_customer_id'] = $this->resolveSessionLoyaltyCustomer($session, 0, null)?->id;

            // Balanced line allocation: part subtotal targets come
            // from allocating the whole subtotal once (spread at most
            // one paisa). Each line is then allocated against the
            // parts' remaining target capacity, so remainder paisa
            // from one line are compensated by the next instead of
            // accumulating (e.g. 280+350 split 3 ways gives exactly
            // 210.00 per guest, not 210.01/210.00/209.99).
            $targets = array_map(
                fn (Money $m) => $m->minor,
                Money::of($totals['subtotal'])->allocate(array_fill(0, $parts, 1)),
            );
            $remaining = $targets;
            $lineShares = [];
            $partSubtotals = array_fill(0, $parts, 0);
            foreach ($items->values() as $i => $item) {
                $shares = Money::of($item->line_total_minor)->allocate($remaining);
                foreach ($shares as $p => $share) {
                    $lineShares[$i][$p] = $share->minor;
                    $partSubtotals[$p] += $share->minor;
                    $remaining[$p] -= $share->minor;
                }
            }

            $partTotals = $this->balanceEvenShares($this->allocateTotals($partSubtotals, $totals), $totals['vat']);

            $invoices = [];
            foreach ($partTotals as $p => $partTotal) {
                $partTotal['loyalty_customer_id'] = $totals['loyalty_customer_id'] ?? null;
                $invoice = $this->createInvoiceRow($branch, $partTotal, $partTotal['total'], $session, null, 'Split '.($p + 1).' of '.$parts);
                $this->writeSplitLines($invoice, $items, $lineShares, $p, $partTotal);
                $invoices[] = $invoice;
            }

            if ($discountBp !== null || $discountMinor !== null) {
                $this->supersedeVoidedHistory($items, $session, null, $invoices[0]);
            }
            $this->refreshOrderCaches($invoices);

            return $invoices;
        });
    }

    /**
     * Split by item groups: each group of order item IDs becomes one
     * invoice; groups must partition the billable items exactly.
     *
     * @param  array<int, array<int, int>>  $groups
     * @return array<int, Invoice>
     */
    public function splitByItems(TableSession $session, array $groups, ?int $discountBp = null, ?int $discountMinor = null): array
    {
        if ($groups === [] || collect($groups)->contains(fn ($g) => $g === [])) {
            throw ValidationException::withMessages(['groups' => 'Split groups must not be empty.']);
        }

        $grouped = collect($groups)->flatten();
        if ($grouped->count() !== $grouped->unique()->count()) {
            throw ValidationException::withMessages(['groups' => 'Split groups must not contain duplicate items.']);
        }

        return DB::transaction(function () use ($session, $groups, $grouped, $discountBp, $discountMinor) {
            $items = $this->lockedBillableItemsForSession($session)->keyBy('id');

            if ($grouped->count() !== $items->count() || $grouped->diff($items->keys())->isNotEmpty()) {
                throw ValidationException::withMessages(['groups' => 'Split groups must cover every billable item exactly once.']);
            }

            $this->guardSplitHistorical($items->values(), $session, $discountBp, $discountMinor);
            $branch = $session->branch()->firstOrFail();
            $loyaltyCustomerId = $this->resolveSessionLoyaltyCustomer($session, 0, null)?->id;

            // The discount (fixed or percentage) is computed once on
            // the whole bill, then allocated across groups; service
            // and VAT follow the same allocation so the group
            // invoices sum exactly to the original bill.
            $totals = $this->computeTotals($items->values(), $discountBp, $discountMinor);
            $groupItems = collect($groups)->map(fn ($group) => collect($group)->map(fn ($id) => $items[$id]));
            $groupSubtotals = $groupItems->map(fn ($g) => (int) $g->sum('line_total_minor'))->all();
            $groupTotals = $this->allocateTotals($groupSubtotals, $totals);

            $invoices = [];
            foreach ($groupItems as $g => $gItems) {
                $groupTotals[$g]['loyalty_customer_id'] = $loyaltyCustomerId;
                $invoices[] = $this->issueInvoiceWithTotals($branch, $gItems, $groupTotals[$g], $session, null, null);
            }

            if ($discountBp !== null || $discountMinor !== null) {
                $this->supersedeVoidedHistory($items->values(), $session, null, $invoices[0]);
            }
            $this->refreshOrderCaches($invoices);

            return $invoices;
        });
    }

    /**
     * Collect every outstanding live invoice of one order in
     * cash as a single aggregate payment (QA round 6 P1).
     *
     * Lock hierarchy is cash-first, exactly like a POS cash
     * payment: cash session -> invoice rows in ID order ->
     * order -> branch -> customers (the nested recordPayment
     * re-locks the same rows inside this transaction). The
     * online board wrapper used to lock invoice/order first and
     * only then reach recordPayment's cash lock, inverting the
     * hierarchy against POS collection and cash refunds and
     * deadlocking on the same invoice.
     *
     * Balances are reselected and revalidated under lock, so a
     * concurrent collector that won the cash lock leaves this
     * attempt seeing the settled balance (collects 0, never
     * double-collects). Idempotent per key: a retry returns the
     * original collected amount.
     */
    public function collectCashForOrder(Branch $branch, Order $order, ?TenantMembership $actor = null, ?string $idempotencyKey = null): int
    {
        $idempotencyKey = trim($idempotencyKey ?? 'online-cash:'.$order->id.':'.bin2hex(random_bytes(16)));
        $this->assertExternalBillingKey($idempotencyKey);

        try {
            return DB::transaction(function () use ($branch, $order, $actor, $idempotencyKey) {
                // Identity gate FIRST, before the cash-session
                // lock: a same-key winner still in flight (even
                // a non-cash settlement on another branch) is
                // waited out, then replayed/conflicted from its
                // committed identity instead of a one-shot
                // reread racing drawer timing.
                $this->lockBillingIdentityGate((int) $branch->tenant_id, $idempotencyKey);
                $this->assertBillingIdentityFree((int) $branch->tenant_id, $idempotencyKey, 'payment');
                $existing = Payment::withoutTenantScope()
                    ->where('tenant_id', $branch->tenant_id)
                    ->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $this->assertCollectCashReplay($existing, $branch, $order);
                }

                return $this->collectCashForOrderLocked($branch, $order, $actor, $idempotencyKey);
            });
        } catch (ValidationException $e) {
            // Concurrent replay timing, sibling of the
            // multi-tender fix: a same-key retry queued on
            // the session row behind the winner and a
            // register close sees no open session only after
            // the winner committed. Return the winner's
            // collected amount; no winner means the cash
            // error stands. The winner is validated against
            // this branch/order, so a squatted key conflicts
            // instead of posing as this collection.
            if (! array_key_exists('cash', $e->errors())) {
                throw $e;
            }
            $winner = Payment::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('idempotency_key', $idempotencyKey)->first();
            if (! $winner) {
                throw $e;
            }

            return $this->assertCollectCashReplay($winner, $branch, $order);
        }
    }

    /**
     * A collect key replays only its own collection: cash at
     * this branch, fully allocated to invoices covering this
     * order, tendered exactly. Anything else squatting the
     * key is a conflict, never this order's collected amount.
     */
    private function assertCollectCashReplay(Payment $existing, Branch $branch, Order $order): int
    {
        $allocations = $existing->allocations()->get();
        $allocated = (int) $allocations->sum('amount_minor');
        $orderInvoiceIds = Invoice::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where(function ($q) use ($order) {
                $q->where('order_id', $order->id)
                    ->orWhereHas('lines', fn ($l) => $l->whereIn('order_item_id', $order->items()->select('id')));
            })
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ((int) $existing->tenant_id !== (int) $branch->tenant_id
            || (int) $existing->branch_id !== (int) $branch->id
            || $existing->method !== 'cash'
            || (int) $existing->amount_minor !== $allocated
            || (int) $existing->tendered_minor !== (int) $existing->amount_minor
            || $allocations->isEmpty()
            || $allocations->contains(fn ($a) => ! in_array((int) $a->invoice_id, $orderInvoiceIds, true))) {
            throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different billing operation.']);
        }

        return (int) $existing->amount_minor;
    }

    private function collectCashForOrderLocked(Branch $branch, Order $order, ?TenantMembership $actor, string $idempotencyKey): int
    {
        return DB::transaction(function () use ($branch, $order, $actor, $idempotencyKey) {
            // Cash session FIRST — before any invoice/order lock.
            $this->openCashSessionFor($branch);

            // Idempotency recheck under the cash-session lock
            // (QA round 7): a concurrent same-key retry passed
            // the pre-transaction check, blocked here until the
            // winner committed, and must return the winner's
            // collected amount — not 0 from the settled balance.
            $winner = Payment::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('idempotency_key', $idempotencyKey)->first();
            if ($winner) {
                return $this->assertCollectCashReplay($winner, $branch, $order);
            }

            $invoiceIds = $order->liveInvoices()->pluck('id')->all();
            $invoices = Invoice::query()
                ->whereIn('id', $invoiceIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);

            // A bill issued after the ID snapshot but before the
            // order lock would be missed silently; stop with a
            // clear instruction instead of under-collecting.
            $currentIds = $lockedOrder->liveInvoices()->pluck('id')->all();
            if (array_diff($currentIds, $invoiceIds) !== []) {
                throw ValidationException::withMessages(['collect' => 'This bill changed while collecting. Review the outstanding invoices and collect again.']);
            }

            $outstanding = $invoices->filter(
                fn (Invoice $invoice) => $invoice->status !== 'voided' && $invoice->balance_minor_cache > 0
            );
            if ($outstanding->isEmpty()) {
                return 0;
            }
            $allocations = $outstanding->mapWithKeys(
                fn (Invoice $invoice) => [$invoice->id => $invoice->balance_minor_cache]
            )->all();
            $total = (int) array_sum($allocations);

            $payment = $this->recordPayment(
                $branch,
                'cash',
                $total,
                $allocations,
                $idempotencyKey,
                $actor,
                $total,
            );

            return (int) $payment->amount_minor;
        });
    }

    /**
     * Record a payment and allocate it across invoices. Validates inside
     * one transaction with row locks: allocation sum <= payment amount,
     * each allocation <= invoice balance. Idempotent per tenant key.
     *
     * @param  array<int, int>  $allocations  invoice_id => amount_minor
     */
    public function recordPayment(
        Branch $branch,
        string $method,
        int $amountMinor,
        array $allocations,
        string $idempotencyKey,
        ?TenantMembership $actor = null,
        ?int $tenderedMinor = null,
        ?string $reference = null,
    ): Payment {
        $idempotencyKey = trim($idempotencyKey);
        $this->assertExternalBillingKey($idempotencyKey);

        return DB::transaction(function () use ($branch, $method, $amountMinor, $allocations, $idempotencyKey, $actor, $tenderedMinor, $reference) {
            $this->lockBillingIdentityGate((int) $branch->tenant_id, $idempotencyKey);
            $this->assertBillingIdentityFree((int) $branch->tenant_id, $idempotencyKey, 'payment');

            return $this->recordPaymentInternal($branch, $method, $amountMinor, $allocations, $idempotencyKey, $actor, $tenderedMinor, $reference);
        });
    }

    /**
     * Internal payment path for derived multi-tender keys, which
     * live in the reserved namespace external callers cannot use.
     * Allocation shapes are validated at runtime, hence mixed.
     *
     * @param  array<mixed>  $allocations  invoice_id => amount_minor
     */
    private function recordPaymentInternal(
        Branch $branch,
        string $method,
        int $amountMinor,
        array $allocations,
        string $idempotencyKey,
        ?TenantMembership $actor = null,
        ?int $tenderedMinor = null,
        ?string $reference = null,
    ): Payment {
        $method = $this->canonicalPaymentMethod($method);
        if ($method === 'credit') {
            throw ValidationException::withMessages(['method' => 'Customer credit is a ledger application, not a payment method.']);
        }
        $reference = $reference !== null ? trim($reference) : null;
        $reference = $reference === '' ? null : $reference;
        if ($amountMinor < 1 || $allocations === []) {
            throw ValidationException::withMessages(['amount' => 'Payment needs an amount and at least one allocation.']);
        }
        $allocationSum = '0';
        foreach ($allocations as $invoiceId => $allocAmount) {
            if (! is_int($invoiceId) || $invoiceId < 1 || ! is_int($allocAmount) || $allocAmount < 1) {
                throw ValidationException::withMessages(['allocations' => 'Allocations need positive integer amounts.']);
            }
            $allocationSum = bcadd($allocationSum, (string) $allocAmount);
        }
        if (bccomp($allocationSum, (string) $amountMinor) > 0) {
            throw ValidationException::withMessages(['allocations' => 'Allocations exceed the payment amount.']);
        }
        if ($method === 'cash') {
            $tenderedMinor ??= $amountMinor;
            if ($tenderedMinor < $amountMinor) {
                throw ValidationException::withMessages(['tendered' => 'Tendered amount is less than the payment amount.']);
            }
        } elseif ($tenderedMinor !== null && $tenderedMinor !== $amountMinor) {
            throw ValidationException::withMessages(['tendered' => 'Non-cash tenders are exact; change is cash-only.']);
        }

        $existing = Payment::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $this->assertPaymentReplay($existing, $branch, $method, $amountMinor, $allocations, $tenderedMinor, $reference);
        }

        try {
            return DB::transaction(function () use ($branch, $method, $amountMinor, $allocations, $idempotencyKey, $actor, $tenderedMinor, $reference) {
                $cashSession = null;
                if ($method === 'cash') {
                    $cashSession = $this->openCashSessionFor($branch);
                }

                $change = null;
                if ($method === 'cash') {
                    $tenderedMinor ??= $amountMinor;
                    if ($tenderedMinor < $amountMinor) {
                        throw ValidationException::withMessages(['tendered' => 'Tendered amount is less than the payment amount.']);
                    }
                    $change = $tenderedMinor - $amountMinor;
                }

                // Deterministic lock order (QA round 3 loyalty
                // P2): ALL involved invoice rows in ID order
                // first, then loyalty customer rows in ID order,
                // then journal/cache mutations. Locking a customer
                // inside the per-allocation loop could deadlock
                // two multi-invoice payments touching the same
                // customers in opposite orders, and unlocked cache
                // writes left loyalty_points_cache stale when
                // different invoices of one customer settled
                // concurrently.
                ksort($allocations);
                $invoices = [];
                foreach ($allocations as $invoiceId => $allocAmount) {
                    $invoices[(int) $invoiceId] = Invoice::query()->lockForUpdate()->findOrFail($invoiceId);
                }
                // Idempotency recheck under the invoice locks
                // (QA round 5): a simultaneous duplicate blocked
                // here until the winner committed; it must return
                // the winner's payment, not fail balance
                // validation against the now-settled invoice.
                $winner = Payment::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($winner) {
                    return $this->assertPaymentReplay($winner, $branch, $method, $amountMinor, $allocations, $tenderedMinor, $reference);
                }
                foreach ($allocations as $invoiceId => $allocAmount) {
                    $invoice = $invoices[(int) $invoiceId];
                    if ((int) $invoice->branch_id !== (int) $branch->id) {
                        throw ValidationException::withMessages(['allocations' => "Invoice #{$invoice->invoice_no} belongs to another branch."]);
                    }
                    if ($invoice->status === 'voided') {
                        throw ValidationException::withMessages(['allocations' => "Invoice #{$invoice->invoice_no} is voided."]);
                    }
                    if ($allocAmount > $invoice->balance_minor_cache) {
                        throw ValidationException::withMessages(['allocations' => "Allocation exceeds balance of invoice #{$invoice->invoice_no}."]);
                    }
                }

                // Lock parent order rows in ID order before any
                // refresh writes them implicitly (QA round 4
                // locking): disjoint multi-invoice payments
                // spanning the same orders then serialize on the
                // same deterministic hierarchy instead of
                // deadlocking on implicit parent writes.
                $orderIds = collect($invoices)
                    ->flatMap(fn (Invoice $invoice) => collect([$invoice->order_id])
                        ->merge($invoice->lines()->join('order_items', 'order_items.id', '=', 'invoice_lines.order_item_id')->pluck('order_items.order_id')))
                    ->filter()->unique()->sort()->values();
                foreach ($orderIds as $orderId) {
                    Order::query()->lockForUpdate()->find($orderId);
                }

                // Branch row LAST, before the payment insert
                // (QA round 5 P1-3): inserting the payment first
                // took an implicit branch FK KEY SHARE, while
                // issuance locks order -> branch FOR UPDATE for
                // invoice numbering — payment holding branch and
                // waiting for order vs issuance holding order and
                // waiting for branch deadlocked. Hierarchy is
                // now cash session -> invoices ID order -> orders
                // ID order -> branch -> customers ID order, the
                // same order-before-branch edge issuance uses.
                Branch::query()->lockForUpdate()->findOrFail($branch->id);

                $payment = Payment::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'cash_register_session_id' => $cashSession?->id,
                    'method' => $method,
                    'amount_minor' => $amountMinor,
                    'tendered_minor' => $method === 'cash' ? $tenderedMinor : null,
                    'change_minor' => $change,
                    'reference' => $reference,
                    'status' => 'captured',
                    'received_by_membership_id' => $actor?->id,
                    'received_at' => now(),
                    'business_date' => BusinessDate::forBranch($branch),
                    'idempotency_key' => $idempotencyKey,
                ]);

                foreach ($allocations as $invoiceId => $allocAmount) {
                    $invoice = $invoices[(int) $invoiceId];
                    $payment->allocations()->create([
                        'tenant_id' => $branch->tenant_id,
                        'invoice_id' => $invoice->id,
                        'amount_minor' => $allocAmount,
                        'allocated_at' => now(),
                        'idempotency_key' => $idempotencyKey.':'.$invoice->id,
                    ]);
                    $invoice->refreshPaymentCache();
                }

                $customerIds = collect($invoices)
                    ->map(fn (Invoice $invoice) => $invoice->loyaltyCustomer()?->id)
                    ->filter()->unique()->sort()->values();
                foreach ($customerIds as $customerId) {
                    Customer::query()->lockForUpdate()->findOrFail($customerId);
                }
                foreach ($invoices as $invoice) {
                    app(LoyaltyService::class)->earnForPaidInvoice($invoice->fresh());
                }

                $this->outbox->record('payment.captured', 'payment', (string) $payment->id, [
                    'method' => $method,
                    'amount_minor' => $amountMinor,
                ]);

                return $payment->fresh('allocations');
            });
        } catch (ValidationException $e) {
            // Concurrent replay timing, sibling of the
            // multi-tender fix: a same-key cash retry queued
            // on the session row behind the winner and a
            // register close sees no open session only after
            // the winner committed. Replay/conflict from the
            // winner payment instead of the cash error; no
            // winner means the cash error stands.
            if (! array_key_exists('cash', $e->errors())) {
                throw $e;
            }
            $winner = Payment::query()->where('idempotency_key', $idempotencyKey)->first();
            if (! $winner) {
                throw $e;
            }

            return $this->assertPaymentReplay($winner, $branch, $method, $amountMinor, $allocations, $tenderedMinor, $reference);
        } catch (QueryException $e) {
            $winner = Payment::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($winner) {
                return $this->assertPaymentReplay($winner, $branch, $method, $amountMinor, $allocations, $tenderedMinor, $reference);
            }
            throw $e;
        }
    }

    /**
     * Derived multi-tender keys are internal evidence, never a
     * caller-chosen key: external payment/credit keys may not
     * squat the reserved namespace (or the pre-identity derived
     * shape), or a direct row could pose as a settlement tender.
     */
    private function assertExternalBillingKey(string $idempotencyKey): void
    {
        $key = trim($idempotencyKey);
        if ($key === '' || str_starts_with($key, 'internal:') || preg_match('/:tender:\d+$/', $key) === 1) {
            throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key is reserved for internal settlement operations.']);
        }
    }

    /**
     * Canonical billing identity gate (Nila residual): one
     * tenant idempotency key names ONE billing operation —
     * payment, credit, settlement, refund or follow-up.
     * Every external entry point takes this advisory gate
     * before any session/invoice/payment lock and holds it
     * to commit, so a same-key rival (even a non-cash
     * settlement whose winner never touches this branch's
     * drawer) is waited out and then replayed/conflicted
     * from the committed identity. A one-shot identity
     * reread on an error path cannot see an uncommitted
     * winner and loses the replay to timing. PostgreSQL
     * advisory xact lock; SQLite serialises writers.
     */
    private function lockBillingIdentityGate(int $tenantId, string $idempotencyKey): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::select(
            'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
            ["dinevara-billing-identity:{$tenantId}:{$idempotencyKey}"],
        );
    }

    /**
     * Squatting guard: the key must not already name a
     * different billing operation (or a payment allocation)
     * in this tenant. Callers hold the identity gate, so
     * the check cannot race a concurrent claim.
     */
    private function assertBillingIdentityFree(int $tenantId, string $idempotencyKey, string $except): void
    {
        $tables = [
            'payment' => 'payments',
            'credit' => 'credit_ledger_entries',
            'settlement' => 'multi_tender_settlements',
            'refund' => 'refunds',
            'followup' => 'outstanding_followups',
        ];
        foreach ($tables as $kind => $table) {
            if ($kind === $except || ! Schema::hasTable($table)) {
                continue;
            }
            if (DB::table($table)->where('tenant_id', $tenantId)->where('idempotency_key', $idempotencyKey)->exists()) {
                throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different billing operation.']);
            }
        }
        if (DB::table('payment_allocations')->where('tenant_id', $tenantId)->where('idempotency_key', $idempotencyKey)->exists()) {
            throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different billing operation.']);
        }
    }

    /** Canonical tender method; aliases never mint a second identity. */
    private function canonicalPaymentMethod(string $method): string
    {
        $normalized = strtolower(trim($method));
        $normalized = str_replace([' ', '-'], '_', $normalized);
        if (in_array($normalized, ['qr', 'bangla_qr', 'qr_payment', 'qr_pay'], true)) {
            throw ValidationException::withMessages(['method' => 'QR is a payment channel, not a tender method; record the underlying bkash, nagad, card or bank payment with its transaction reference.']);
        }
        $aliases = [
            'b_kash' => 'bkash',
            'credit_card' => 'card',
            'debit_card' => 'card',
            'bank_transfer' => 'bank',
            'customer_credit' => 'credit',
        ];
        $canonical = $aliases[$normalized] ?? $normalized;
        if (! in_array($canonical, [...Payment::METHODS, 'credit'], true)) {
            throw ValidationException::withMessages(['method' => 'Unknown payment method.']);
        }

        return $canonical;
    }

    /**
     * A payment key replays only its own payload (plan 10.5):
     * same key with a different branch/method/amount/allocation/
     * tendered/reference is a conflict, never a silent alias.
     *
     * @param  array<int, int>  $allocations
     */
    private function assertPaymentReplay(Payment $existing, Branch $branch, string $method, int $amountMinor, array $allocations, ?int $tenderedMinor, ?string $reference): Payment
    {
        $existingAllocations = $existing->allocations()
            ->orderBy('invoice_id')
            ->pluck('amount_minor', 'invoice_id')
            ->map(fn ($amount) => (int) $amount)
            ->all();
        $expectedAllocations = $allocations;
        ksort($expectedAllocations);
        $tenderedMatches = $method === 'cash'
            ? (int) $existing->tendered_minor === ($tenderedMinor ?? $amountMinor)
            : $existing->tendered_minor === null;
        if ((int) $existing->tenant_id !== (int) $branch->tenant_id
            || (int) $existing->branch_id !== (int) $branch->id
            || $existing->method !== $method
            || (int) $existing->amount_minor !== $amountMinor
            || $existingAllocations !== $expectedAllocations
            || ! $tenderedMatches
            || ($existing->reference !== null ? trim((string) $existing->reference) : null) !== $reference) {
            throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different payment.']);
        }

        return $existing->fresh('allocations');
    }

    public function voidInvoice(Invoice $invoice, string $reason, TenantMembership $actor): Invoice
    {
        return DB::transaction(function () use ($invoice, $reason, $actor) {
            // Lock the table session first (same order as
            // TableSessionActions::close) so a void cannot race a
            // closure coverage check and silently uncover items.
            if ($invoice->table_session_id !== null) {
                TableSession::query()->lockForUpdate()->find($invoice->table_session_id);
            }
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status === 'voided') {
                throw ValidationException::withMessages(['invoice' => 'Invoice is already voided.']);
            }
            if ($locked->paid_minor_cache > 0) {
                throw ValidationException::withMessages(['invoice' => 'A paid invoice cannot be voided; refund it instead.']);
            }
            // Refunded-invoice immutability (v1 hardening): any
            // historical payment allocation or refund row makes
            // the invoice part of settled financial history — even
            // a fully refunded invoice whose paid cache returned
            // to zero. Voiding it would orphan allocations,
            // refunds and loyalty reversals, so reject before any
            // mutation; history stays byte-identical.
            // Schema guards keep legacy void working while
            // migration 000039 is rolled back (tables absent).
            if ($locked->allocations()->exists() || $locked->refunds()->exists()
                || (Schema::hasTable('credit_ledger_entries')
                    && CreditLedgerEntry::withoutTenantScope()->where('invoice_id', $locked->id)->exists())
                || (Schema::hasTable('outstanding_followups')
                    && OutstandingFollowup::withoutTenantScope()->where('invoice_id', $locked->id)->where('entry_type', '!=', 'reminder')->exists())) {
                throw ValidationException::withMessages(['invoice' => 'An invoice with payment or refund history cannot be voided.']);
            }

            $locked->forceFill(['status' => 'voided', 'voided_at' => now(), 'void_reason' => $reason, 'version' => $locked->version + 1])->save();
            $this->refreshOrderCaches([$locked]);
            app(LoyaltyService::class)->refundForVoidedInvoice($locked);
            $this->outbox->record('invoice.voided', 'invoice', (string) $locked->id, ['reason' => $reason, 'by' => $actor->id]);

            return $locked;
        });
    }

    /**
     * Request a refund against one payment allocation
     * (P3-04a, plan 7). Cashier and above may request; the
     * request reserves against BOTH limits — payment-level
     * (approved + paid + requested refunds for the payment
     * never exceed the captured amount) and allocation-level
     * (refunds against one invoice never exceed that
     * invoice's allocation from the payment, Fixture D).
     * Lock order payment -> invoice serialises competing
     * requests on either limit. The idempotency key is
     * tenant-scoped with a payload hash: same key + same
     * payload replays the original, different payload is a
     * conflict (plan 10.5). Authorisation is checked before
     * any replay lookup, so an unauthorised actor cannot use
     * a key to read a refund back.
     */
    public function requestRefund(TenantMembership $actor, Payment $payment, Invoice $invoice, int $amountMinor, string $reasonCode, string $idempotencyKey): Refund
    {
        $reasonCode = trim($reasonCode);
        $idempotencyKey = trim($idempotencyKey);
        $this->assertExternalBillingKey($idempotencyKey);
        if ($amountMinor < 1 || $reasonCode === '' || $idempotencyKey === '') {
            throw ValidationException::withMessages(['amount' => 'A refund needs a positive amount, a reason and an idempotency key.']);
        }
        if ((int) $payment->tenant_id !== (int) $invoice->tenant_id
            || (int) $payment->branch_id !== (int) $invoice->branch_id) {
            throw ValidationException::withMessages(['invoice' => 'Payment and invoice do not belong to the same branch.']);
        }
        $this->freshRefundActor($actor, (int) $payment->tenant_id, (int) $payment->branch_id, 'billing.refunds.request');
        $payloadHash = $this->refundPayloadHash($payment->id, $invoice->id, $amountMinor, $reasonCode);

        try {
            return DB::transaction(function () use ($actor, $payment, $invoice, $amountMinor, $reasonCode, $idempotencyKey, $payloadHash) {
                $this->lockBillingIdentityGate((int) $payment->tenant_id, $idempotencyKey);
                $this->assertBillingIdentityFree((int) $payment->tenant_id, $idempotencyKey, 'refund');
                $lockedPayment = Payment::withoutTenantScope()->lockForUpdate()->findOrFail($payment->id);
                $lockedInvoice = Invoice::withoutTenantScope()->lockForUpdate()->findOrFail($invoice->id);
                if ((int) $lockedPayment->tenant_id !== (int) $lockedInvoice->tenant_id
                    || (int) $lockedPayment->branch_id !== (int) $lockedInvoice->branch_id) {
                    throw ValidationException::withMessages(['invoice' => 'Payment and invoice do not belong to the same branch.']);
                }
                // Re-read the actor under the locks: a role or
                // branch change that committed while this
                // request waited must not be acted on stale.
                $freshActor = $this->freshRefundActor($actor, (int) $lockedPayment->tenant_id, (int) $lockedPayment->branch_id, 'billing.refunds.request');

                $existing = Refund::withoutTenantScope()
                    ->where('tenant_id', $lockedPayment->tenant_id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing) {
                    $this->assertRefundReplay($existing, $payloadHash, $lockedPayment->id, $lockedInvoice->id, $amountMinor, $reasonCode);

                    return $existing;
                }
                if ($lockedPayment->status !== 'captured' || $lockedInvoice->status === 'voided') {
                    throw ValidationException::withMessages(['payment' => 'Only a captured payment on a live invoice can be refunded.']);
                }
                $this->assertRefundCaps($lockedPayment, $lockedInvoice, $amountMinor, ['requested', 'approved', 'paid']);

                $refund = Refund::create([
                    'tenant_id' => $lockedPayment->tenant_id,
                    'branch_id' => $lockedPayment->branch_id,
                    'payment_id' => $lockedPayment->id,
                    'invoice_id' => $lockedInvoice->id,
                    'amount_minor' => $amountMinor,
                    'reason_code' => $reasonCode,
                    'requested_by_membership_id' => $freshActor->id,
                    'status' => 'requested',
                    'idempotency_key' => $idempotencyKey,
                    'idempotency_payload_hash' => $payloadHash,
                    'original_payment_amount_snapshot' => $lockedPayment->amount_minor,
                    'original_invoice_total_snapshot' => $lockedInvoice->total_minor,
                ]);
                $this->outbox->record('refund.requested', 'refund', (string) $refund->id, ['amount_minor' => $amountMinor], (int) $refund->tenant_id);

                return $refund;
            });
        } catch (QueryException $e) {
            // A concurrent same-key request on a different
            // payment/invoice pair won the unique index while
            // this one held unrelated locks. Replay or conflict
            // from the winner; never surface the raw violation.
            $winner = Refund::withoutTenantScope()
                ->where('tenant_id', $payment->tenant_id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if (! $winner) {
                throw $e;
            }
            $this->assertRefundReplay($winner, $payloadHash, $payment->id, $invoice->id, $amountMinor, $reasonCode);

            return $winner;
        }
    }

    /**
     * Approve a requested refund (plan 7): owner, or manager
     * up to the cumulative ceiling across related refunds —
     * approved + paid refunds on the same payment OR the same
     * invoice aggregate, so splitting a large refund cannot
     * bypass the BDT 2,000 manager ceiling; above it the
     * owner must approve. Both refund limits are revalidated
     * on locked rows, so a legacy/direct over-cap request
     * cannot be approved into existence. Lock order payment
     * -> invoice -> refund serialises related approvals on
     * either relation.
     */
    public function approveRefund(Refund $refund, TenantMembership $approver): Refund
    {
        return DB::transaction(function () use ($refund, $approver) {
            [$lockedPayment, $lockedInvoice, $locked] = $this->lockRefundContext($refund);
            $freshApprover = $this->freshRefundActor($approver, (int) $locked->tenant_id, (int) $locked->branch_id, 'billing.refunds.approve');
            if ($locked->status !== 'requested') {
                throw ValidationException::withMessages(['refund' => 'Only a requested refund can be approved.']);
            }
            $this->assertRefundCaps($lockedPayment, $lockedInvoice, (int) $locked->amount_minor, ['approved', 'paid'], (int) $locked->id);
            if ($freshApprover->role !== 'owner') {
                $ceiling = $this->refundManagerCeilingMinor((int) $locked->tenant_id, (int) $locked->branch_id);
                $related = (string) Refund::withoutTenantScope()
                    ->where('tenant_id', $locked->tenant_id)
                    ->whereIn('status', ['approved', 'paid'])
                    ->where(fn ($q) => $q->where('payment_id', $locked->payment_id)->orWhere('invoice_id', $locked->invoice_id))
                    ->sum('amount_minor');
                if (bccomp(bcadd($related, (string) $locked->amount_minor), (string) $ceiling) > 0) {
                    throw new AuthorizationException(
                        'This refund takes related refunds above the manager ceiling; the owner must approve it.',
                    );
                }
            }
            $locked->forceFill([
                'status' => 'approved',
                'approved_by_membership_id' => $freshApprover->id,
                'approved_at' => now(),
            ])->save();
            $this->outbox->record('refund.approved', 'refund', (string) $locked->id, ['amount_minor' => $locked->amount_minor], (int) $locked->tenant_id);

            return $locked;
        });
    }

    /**
     * Reject a requested refund. Rejection is terminal,
     * records who/why, and frees the amount the request had
     * reserved against both refund limits.
     */
    public function rejectRefund(Refund $refund, TenantMembership $actor, string $reason): Refund
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A rejection reason is required.']);
        }

        return DB::transaction(function () use ($refund, $actor, $reason) {
            [, , $locked] = $this->lockRefundContext($refund);
            $freshActor = $this->freshRefundActor($actor, (int) $locked->tenant_id, (int) $locked->branch_id, 'billing.refunds.approve');
            if ($locked->status !== 'requested') {
                throw ValidationException::withMessages(['refund' => 'Only a requested refund can be rejected.']);
            }
            $locked->forceFill([
                'status' => 'rejected',
                'rejected_by_membership_id' => $freshActor->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ])->save();
            $this->outbox->record('refund.rejected', 'refund', (string) $locked->id, ['amount_minor' => $locked->amount_minor], (int) $locked->tenant_id);

            return $locked;
        });
    }

    /**
     * Pay an approved refund. The explicit actor must hold
     * billing.refunds.pay (owner/manager/cashier) on a fresh
     * membership row for the refund's tenant and branch;
     * approval alone never authorises an arbitrary caller to
     * move money. A cash refund attaches to the open cash
     * session and is counted exactly once in reconciliation —
     * as a paid cash refund by refund ID, never as a cash
     * movement (spec 8.4/8.5). Both refund limits are
     * revalidated before money moves, so a legacy/direct
     * approved refund beyond either cap cannot be paid.
     *
     * Canonical refund lock order (Nila P1): cash session
     * (cash only) -> payment -> invoice -> refund -> orders.
     * Request locks payment -> invoice, approve/reject lock
     * payment -> invoice -> refund, and cash payments/close
     * take the cash session first, so a duplicate approval
     * racing payment serialises on the payment row instead of
     * deadlocking refund-vs-payment.
     */
    public function payRefund(TenantMembership $actor, Refund $refund): Refund
    {
        $preRefund = Refund::withoutTenantScope()->findOrFail($refund->id);
        $this->assertRefundTenantContext((int) $preRefund->tenant_id);
        $this->freshRefundActor($actor, (int) $preRefund->tenant_id, (int) $preRefund->branch_id, 'billing.refunds.pay');
        $prePayment = Payment::withoutTenantScope()->findOrFail($preRefund->payment_id);
        if ((int) $prePayment->tenant_id !== (int) $preRefund->tenant_id
            || (int) $prePayment->branch_id !== (int) $preRefund->branch_id) {
            throw ValidationException::withMessages(['refund' => 'Refund payment and invoice do not belong to the same branch.']);
        }

        return DB::transaction(function () use ($actor, $preRefund, $prePayment) {
            $cashSessionId = null;
            if ($prePayment->method === 'cash') {
                $cashSessionId = $this->openCashSessionFor(
                    Branch::withoutTenantScope()->findOrFail($prePayment->branch_id),
                )->id;
            }
            $lockedPayment = Payment::withoutTenantScope()->lockForUpdate()->findOrFail($prePayment->id);
            $invoice = Invoice::withoutTenantScope()->lockForUpdate()->findOrFail($preRefund->invoice_id);
            $locked = Refund::withoutTenantScope()->lockForUpdate()->findOrFail($preRefund->id);
            if ((int) $locked->payment_id !== (int) $lockedPayment->id
                || (int) $locked->invoice_id !== (int) $invoice->id
                || (int) $locked->tenant_id !== (int) $lockedPayment->tenant_id
                || (int) $locked->tenant_id !== (int) $invoice->tenant_id
                || (int) $locked->branch_id !== (int) $lockedPayment->branch_id
                || (int) $locked->branch_id !== (int) $invoice->branch_id
                || $lockedPayment->method !== $prePayment->method) {
                throw ValidationException::withMessages(['refund' => 'Refund payment and invoice do not belong to the same branch.']);
            }
            // Re-read the actor under the locks: a role, branch
            // or status change that committed while this payment
            // waited must not be acted on stale.
            $freshActor = $this->freshRefundActor($actor, (int) $locked->tenant_id, (int) $locked->branch_id, 'billing.refunds.pay');
            if ($locked->status !== 'approved') {
                throw ValidationException::withMessages(['refund' => 'Only an approved refund can be paid.']);
            }
            $this->assertRefundCaps($lockedPayment, $invoice, (int) $locked->amount_minor, ['approved', 'paid'], (int) $locked->id);

            $orderIds = collect([$invoice->order_id])
                ->merge($invoice->lines()->join('order_items', 'order_items.id', '=', 'invoice_lines.order_item_id')->pluck('order_items.order_id'))
                ->filter()->unique()->sort()->values();
            foreach ($orderIds as $orderId) {
                Order::withoutTenantScope()->lockForUpdate()->find($orderId);
            }
            $locked->forceFill([
                'status' => 'paid',
                'paid_at' => now(),
                'paid_by_membership_id' => $freshActor->id,
                'cash_register_session_id' => $cashSessionId,
            ])->save();
            $invoice->refreshPaymentCache();
            // Refunds reverse loyalty: claw back earned points and
            // restore redeemed ones for the refunded share.
            app(LoyaltyService::class)->reverseForRefund($invoice->fresh(), $locked);
            $this->outbox->record('refund.paid', 'refund', (string) $locked->id, [
                'amount_minor' => $locked->amount_minor,
                'paid_by_membership_id' => $freshActor->id,
            ], (int) $locked->tenant_id);

            return $locked;
        });
    }

    /**
     * Tenant-scoped cache/loyalty reads inside refund payment
     * must never run under another tenant's ambient context.
     * No context (jobs/tests calling with an explicit actor)
     * is fine; a mismatched context fails closed.
     */
    private function assertRefundTenantContext(int $tenantId): void
    {
        $contextTenantId = app(TenantContext::class)->id();
        if ($contextTenantId !== null && $contextTenantId !== $tenantId) {
            throw new AuthorizationException('You cannot perform this refund action for this branch.');
        }
    }

    /**
     * Reload the acting membership and check tenant, branch
     * pin and ability on the fresh row — a stale in-memory
     * membership (role/branch/status changed since it was
     * loaded) must not authorise a refund action.
     */
    private function freshRefundActor(TenantMembership $actor, int $tenantId, int $branchId, string $ability): TenantMembership
    {
        $fresh = TenantMembership::withoutTenantScope()->find($actor->id);
        if ($fresh === null
            || (int) $fresh->tenant_id !== $tenantId
            || ($fresh->branch_id !== null && (int) $fresh->branch_id !== $branchId)
            || ! RolePermissions::allows($fresh, $ability)) {
            throw new AuthorizationException('You cannot perform this refund action for this branch.');
        }

        return $fresh;
    }

    private function refundPayloadHash(int $paymentId, int $invoiceId, int $amountMinor, string $reasonCode): string
    {
        return hash('sha256', json_encode([$paymentId, $invoiceId, $amountMinor, $reasonCode], JSON_THROW_ON_ERROR));
    }

    private function assertRefundReplay(Refund $existing, string $payloadHash, int $paymentId, int $invoiceId, int $amountMinor, string $reasonCode): void
    {
        $matches = $existing->idempotency_payload_hash !== null
            ? hash_equals((string) $existing->idempotency_payload_hash, $payloadHash)
            : (int) $existing->payment_id === $paymentId
                && (int) $existing->invoice_id === $invoiceId
                && (int) $existing->amount_minor === $amountMinor
                && $existing->reason_code === $reasonCode;
        if (! $matches) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This idempotency key was already used for a different refund.',
            ]);
        }
    }

    /**
     * Both refund limits (plan 7) on locked payment/invoice
     * rows, in exact bcmath minor units. $statuses is the set
     * that reserves against the caps at this stage: request
     * counts requested + approved + paid; approval/payment
     * revalidate approved + paid excluding the candidate.
     *
     * @param  list<string>  $statuses
     */
    private function assertRefundCaps(Payment $payment, Invoice $invoice, int $amountMinor, array $statuses, ?int $excludeRefundId = null): void
    {
        $allocated = (string) PaymentAllocation::withoutTenantScope()
            ->where('tenant_id', $payment->tenant_id)
            ->where('payment_id', $payment->id)
            ->where('invoice_id', $invoice->id)
            ->sum('amount_minor');
        $allocationRefunded = (string) Refund::withoutTenantScope()
            ->where('tenant_id', $payment->tenant_id)
            ->where('payment_id', $payment->id)
            ->where('invoice_id', $invoice->id)
            ->whereIn('status', $statuses)
            ->when($excludeRefundId !== null, fn ($q) => $q->whereKeyNot($excludeRefundId))
            ->sum('amount_minor');
        if (bccomp(bcadd($allocationRefunded, (string) $amountMinor), $allocated) > 0) {
            throw ValidationException::withMessages(['amount' => 'Refund exceeds the refundable amount for this payment allocation.']);
        }

        $paymentRefunded = (string) Refund::withoutTenantScope()
            ->where('tenant_id', $payment->tenant_id)
            ->where('payment_id', $payment->id)
            ->whereIn('status', $statuses)
            ->when($excludeRefundId !== null, fn ($q) => $q->whereKeyNot($excludeRefundId))
            ->sum('amount_minor');
        if (bccomp(bcadd($paymentRefunded, (string) $amountMinor), (string) $payment->amount_minor) > 0) {
            throw ValidationException::withMessages(['amount' => 'Refund exceeds the refundable amount for this payment.']);
        }
    }

    /**
     * Lock payment -> invoice -> refund for an existing
     * refund and verify the three rows agree on tenant and
     * branch. Must run inside a transaction.
     *
     * @return array{Payment, Invoice, Refund}
     */
    private function lockRefundContext(Refund $refund): array
    {
        $pre = Refund::withoutTenantScope()->findOrFail($refund->id);
        $payment = Payment::withoutTenantScope()->lockForUpdate()->findOrFail($pre->payment_id);
        $invoice = Invoice::withoutTenantScope()->lockForUpdate()->findOrFail($pre->invoice_id);
        $locked = Refund::withoutTenantScope()->lockForUpdate()->findOrFail($refund->id);
        if ((int) $locked->tenant_id !== (int) $payment->tenant_id
            || (int) $locked->tenant_id !== (int) $invoice->tenant_id
            || (int) $locked->branch_id !== (int) $payment->branch_id
            || (int) $locked->branch_id !== (int) $invoice->branch_id) {
            throw ValidationException::withMessages(['refund' => 'Refund payment and invoice do not belong to the same branch.']);
        }

        return [$payment, $invoice, $locked];
    }

    /**
     * Manager cumulative approval ceiling (plan 11.5: BDT
     * 2,000 default), tenant-configurable with branch
     * override, read fresh inside the approval transaction.
     */
    private function refundManagerCeilingMinor(int $tenantId, int $branchId): int
    {
        $setting = TenantSetting::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('key', 'billing.refund_manager_ceiling_minor')
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))
            ->orderByRaw('branch_id IS NULL') // branch-specific first
            ->first();
        /** @var mixed $value */
        $value = $setting?->value;
        $value = is_array($value) && array_key_exists('v', $value) ? $value['v'] : $value;

        return is_int($value) && $value >= 0 ? $value : 200_000;
    }

    // --- internals ---

    /**
     * Billable items with row locks held. Must run inside a
     * transaction: locking the session and item rows serializes
     * concurrent issuance, and the already-invoiced recheck under
     * the lock prevents the same item being billed twice.
     */
    private function lockedBillableItemsForSession(TableSession $session)
    {
        TableSession::query()->lockForUpdate()->findOrFail($session->id);
        // Orders before items, ID order (QA round 5 hierarchy:
        // session -> orders -> items -> branch): kitchen and
        // voidItem take order -> item, and issuance later locks
        // branch for numbering then refreshes order caches —
        // pre-locking orders here keeps every edge one-way.
        Order::query()
            ->where('table_session_id', $session->id)
            ->where('order_status', '!=', 'cancelled')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return $this->residualBillableItems(
            OrderItem::query()
                // Cancelled orders are never billable — same
                // definition TableSession coverage uses.
                ->whereIn('order_id', $session->orders()->where('order_status', '!=', 'cancelled')->select('id'))
                ->whereNull('voided_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
        );
    }

    /**
     * Allocate whole-bill components across shares proportionally
     * (largest-remainder, integer paisa). Each share reconciles on
     * its own (subtotal - discount + service + VAT = total; VAT is
     * extracted inside the total in inclusive mode) and the shares
     * sum exactly to the original bill.
     *
     * @param  array<int, int>  $shareSubtotals
     * @return array<int, array{subtotal: int, discount: int, service: int, vat: int, total: int}>
     */
    private function allocateTotals(array $shareSubtotals, array $totals): array
    {
        $discounts = Money::of($totals['discount'])->allocate($shareSubtotals);
        $discounted = [];
        foreach ($shareSubtotals as $i => $subtotal) {
            $discounted[$i] = $subtotal - $discounts[$i]->minor;
        }
        $services = Money::of($totals['service'])->allocate($discounted);

        if ($this->settings->vatMode() === 'inclusive') {
            $shareTotals = [];
            foreach ($discounted as $i => $amount) {
                $shareTotals[$i] = $amount + $services[$i]->minor;
            }
            $vats = Money::of($totals['vat'])->allocate($shareTotals);
        } else {
            $vatBases = [];
            foreach ($discounted as $i => $amount) {
                $vatBases[$i] = $amount + $services[$i]->minor;
            }
            $vats = Money::of($totals['vat'])->allocate($vatBases);
            $shareTotals = [];
            foreach ($vatBases as $i => $base) {
                $shareTotals[$i] = $base + $vats[$i]->minor;
            }
        }

        $result = [];
        foreach ($shareSubtotals as $i => $subtotal) {
            $result[$i] = [
                'subtotal' => $subtotal,
                'discount' => $discounts[$i]->minor,
                'service' => $services[$i]->minor,
                'vat' => $vats[$i]->minor,
                'total' => $shareTotals[$i],
            ];
        }

        return $result;
    }

    /**
     * Guarantee that even-split payable shares differ by at most one
     * paisa. Component allocations can each be off by a paisa in
     * opposite directions, so shift single paisa between the largest
     * and smallest shares (VAT first, then service, then discount in
     * reverse) until the spread is at most one. Every shift preserves
     * the component totals and per-invoice reconciliation.
     *
     * @param  array<int, array{subtotal: int, discount: int, service: int, vat: int, total: int}>  $shares
     * @return array<int, array{subtotal: int, discount: int, service: int, vat: int, total: int}>
     */
    private function balanceEvenShares(array $shares, int $vatTotal): array
    {
        $inclusive = $this->settings->vatMode() === 'inclusive';

        for ($guard = 0; $guard < 1000; $guard++) {
            $totals = array_column($shares, 'total');
            $max = array_search(max($totals), $totals, true);
            $min = array_search(min($totals), $totals, true);
            if ($max === $min || $totals[$max] - $totals[$min] <= 1) {
                break;
            }

            if (! $inclusive && $shares[$max]['vat'] > 0) {
                $shares[$max]['vat']--;
                $shares[$min]['vat']++;
            } elseif ($shares[$max]['service'] > 0) {
                $shares[$max]['service']--;
                $shares[$min]['service']++;
            } elseif ($shares[$min]['discount'] > 0) {
                $shares[$max]['discount']++;
                $shares[$min]['discount']--;
            } else {
                break;
            }

            foreach ([$max, $min] as $i) {
                $shares[$i]['total'] = $shares[$i]['subtotal'] - $shares[$i]['discount'] + $shares[$i]['service']
                    + ($inclusive ? 0 : $shares[$i]['vat']);
            }
        }

        if ($inclusive) {
            // VAT sits inside the total; re-allocate it against the
            // final balanced totals.
            $vats = Money::of($vatTotal)->allocate(array_column($shares, 'total'));
            foreach ($shares as $i => $share) {
                $shares[$i]['vat'] = $vats[$i]->minor;
            }
        }

        return $shares;
    }

    /**
     * Coverage-aware billable items (v1 hardening): an item is
     * billable for its uncovered residual — line total minus the
     * invoice lines on non-voided invoices — not merely when it
     * has no invoice line at all. Voiding one even-split share
     * therefore leaves a residual that can be invoiced again
     * exactly, instead of a partially covered item that no
     * issuance path could ever bill and closure could never
     * accept. Returned clones carry the residual as
     * line_total_minor; the stored order items are untouched.
     * Zero-price lines stay billable at zero only when never
     * invoiced, preserving complimentary behaviour.
     */
    private function residualBillableItems($items)
    {
        $items = collect($items)->values();
        if ($items->isEmpty()) {
            return $items;
        }

        $covered = InvoiceLine::query()
            ->whereIn('order_item_id', $items->pluck('id'))
            ->whereHas('invoice', fn ($q) => $q->where('status', '!=', 'voided'))
            ->groupBy('order_item_id')
            ->selectRaw('order_item_id, SUM(line_total_minor) as covered_minor')
            ->pluck('covered_minor', 'order_item_id');

        return $items
            ->map(function (OrderItem $item) use ($covered) {
                $residual = (int) $item->line_total_minor - (int) ($covered[$item->id] ?? 0);
                if ($residual < 0 || ($residual === 0 && (int) $item->line_total_minor > 0)) {
                    return null;
                }
                if ($residual === 0 && isset($covered[$item->id])) {
                    return null;
                }
                $clone = clone $item;
                $clone->line_total_minor = $residual;

                return $clone;
            })
            ->filter()
            ->values();
    }

    /**
     * Historical partition issuance (v1 hardening + P2 policy A,
     * MH delegation 2026-12-23: preserve the historical deal,
     * charge new purchases normally).
     *
     * If voided invoice(s) on this session/order exactly
     * partition part of the billable residual, reissue copies
     * with identical subtotal, discount, service, VAT, delivery
     * fee, total and lines — no recomputation, so nothing is
     * duplicated or shifted by allocation rounding. Truly new
     * chargeable items left over are billed on a SEPARATE
     * invoice under normal rules in the same transaction: the
     * voided share's discount is neither lost (old behaviour D,
     * ৳573.30 on the QA example) nor extended to new items
     * (policy C); policy A totals ৳557.86 there.
     *
     * An explicit discount/loyalty input applies to the
     * new-items invoice only when new items exist. With no new
     * items it remains an override of the historical snapshot
     * and ordinary residual billing applies (QA round 3
     * BLOCKER B: explicit POS "0" overrides, blank does not).
     *
     * Returns every invoice issued, or null when no voided
     * invoice exactly partitions part of the residual, or the
     * leftover residual touches voided history that did not
     * match exactly (conservative fallback to ordinary billing
     * rather than partially preserving history). Invoices that
     * redeemed loyalty points are never copied: their points
     * were restored on void and must be redeemed afresh.
     *
     * @return array<int, Invoice>|null
     */
    private function issueWithHistoricalPartition(Branch $branch, $items, ?TableSession $session, ?Order $order, ?string $customerLabel, ?int $discountBp, ?int $discountMinor, int $loyaltyPoints, ?Customer $loyaltyCustomer, int $deliveryFeeMinor): ?array
    {
        $match = $this->matchVoidedPartition($items, $session, $order);
        if ($match === null) {
            return null;
        }
        [$matched, $remainingItems] = $match;

        $hasNewChargeable = $remainingItems->contains(fn (OrderItem $item) => (int) $item->line_total_minor > 0);
        $explicitOverride = $discountBp !== null || $discountMinor !== null || $loyaltyPoints > 0;
        if (! $hasNewChargeable && $explicitOverride) {
            return null;
        }

        $invoices = $this->copyVoidedInvoices($branch, $matched, $session, $order, $customerLabel);

        if (! $hasNewChargeable) {
            // New complimentary items added after the void are
            // not in the voided snapshot; append each zero-price
            // line once to the reissued invoice so it survives
            // on the receipt without changing historical totals
            // (QA round 3 edge).
            $last = $invoices[array_key_last($invoices)];
            $this->appendZeroLines($last, $remainingItems);
            $invoices[array_key_last($invoices)] = $last->fresh('lines');

            return $invoices;
        }

        // New items (including any new complimentary lines, so
        // they appear on the new receipt exactly once) bill
        // normally; a delivery fee already inside the copied
        // snapshot is never charged twice.
        $copiedDelivery = (int) collect($matched)->sum('delivery_fee_minor');
        $invoices[] = $this->issueInvoice(
            $branch, $remainingItems, $discountBp, $discountMinor, $session, $order, $customerLabel,
            max(0, $deliveryFeeMinor - $copiedDelivery), $loyaltyPoints, $loyaltyCustomer,
        );

        return $invoices;
    }

    /**
     * Match voided invoice(s) against the billable residual.
     * Returns [matched voided invoices, remaining billable
     * items] or null when nothing matches exactly.
     *
     * @return array{0: array<int, Invoice>, 1: Collection<int, OrderItem>}|null
     */
    private function matchVoidedPartition($items, ?TableSession $session, ?Order $order): ?array
    {
        $items = collect($items)->values();
        $residual = [];
        foreach ($items as $item) {
            if ((int) $item->line_total_minor > 0) {
                $residual[(int) $item->id] = (int) $item->line_total_minor;
            }
        }
        // Complimentary-only residual can still match a voided
        // complimentary-only invoice below (QA round 4).

        $voided = Invoice::query()
            ->where('status', 'voided')
            ->whereNull('superseded_by_invoice_id')
            ->where('loyalty_points_redeemed', 0)
            ->where('loyalty_discount_minor', 0)
            ->when($session !== null, fn ($q) => $q->where('table_session_id', $session->id))
            ->when($session === null && $order !== null, fn ($q) => $q->where('order_id', $order->id))
            ->whereHas('lines', fn ($q) => $q->whereIn('order_item_id', $items->pluck('id')->all()))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // Every line of a copied invoice — including complimentary
        // zero-price lines, which never appear in the residual map
        // (residualBillableItems excludes covered zero lines) —
        // must belong to the billing scope; otherwise a foreign
        // zero line could be silently duplicated. When an order is
        // supplied (issueForOrder on a dining order passes both
        // session and order) the ORDER is the scope: a voided
        // session invoice mixing this order's chargeable item with
        // a sibling order's complimentary item is not an exact
        // partition of this order's residual and must not be
        // copied into this order's invoice (QA round 2). Session
        // scope applies only when no order is supplied. Voided
        // items and items on cancelled orders are never in scope:
        // their snapshot lines must not be resurrected.
        $scopeItemIds = OrderItem::query()
            ->when($order !== null, fn ($q) => $q->where('order_id', $order->id))
            ->when($order === null && $session !== null, fn ($q) => $q->whereIn('order_id', $session->orders()->select('id')))
            ->whereNull('voided_at')
            ->whereHas('order', fn ($q) => $q->where('order_status', '!=', 'cancelled'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $matched = [];
        foreach ($voided as $invoice) {
            $lines = $invoice->lines()->get();
            $fits = $lines->isNotEmpty();
            foreach ($lines as $line) {
                if (! isset($scopeItemIds[(int) $line->order_item_id])
                    || ($residual[(int) $line->order_item_id] ?? 0) < (int) $line->line_total_minor) {
                    $fits = false;
                    break;
                }
            }
            if (! $fits) {
                continue;
            }
            foreach ($lines as $line) {
                // Zero-price complimentary lines have no residual
                // entry; subtracting them crashed with "Undefined
                // array key" (QA P1, 2026-12-23). They are still
                // copied verbatim, preserving the snapshot.
                if (isset($residual[(int) $line->order_item_id])) {
                    $residual[(int) $line->order_item_id] -= (int) $line->line_total_minor;
                }
            }
            $matched[] = $invoice;
        }
        // Complimentary-only voided invoices (every line zero)
        // whose lines are all in scope and still billable at
        // zero are copied too, so the historical zero-price
        // receipt line is never omitted beside a positive
        // invoice (QA round 4). Positive matching above only
        // sees residual IDs, which zero lines never enter.
        $zeroBillableIds = $items
            ->filter(fn (OrderItem $item) => (int) $item->line_total_minor === 0)
            ->pluck('id')->map(fn ($id) => (int) $id)->flip();
        if ($zeroBillableIds->isNotEmpty()) {
            $alreadyMatched = collect($matched)->pluck('id')->flip();
            foreach ($voided as $invoice) {
                if (isset($alreadyMatched[$invoice->id])) {
                    continue;
                }
                $lines = $invoice->lines()->get();
                if ($lines->isEmpty() || $lines->contains(fn ($l) => (int) $l->line_total_minor > 0)) {
                    continue;
                }
                $fits = $lines->every(fn ($l) => isset($scopeItemIds[(int) $l->order_item_id]) && isset($zeroBillableIds[(int) $l->order_item_id]));
                if ($fits) {
                    $matched[] = $invoice;
                }
            }
        }
        if ($matched === []) {
            return null;
        }

        $copiedItemIds = collect($matched)
            ->flatMap(fn ($voidedInvoice) => $voidedInvoice->lines()->pluck('order_item_id'))
            ->map(fn ($id) => (int) $id)
            ->flip();

        // Leftover chargeable residual must be truly new: if it
        // touches any voided invoice in scope that did not match
        // exactly (including a partially consumed matched item),
        // preserving only part of history could misprice the
        // rest — fall back to ordinary billing for everything.
        $remainingChargeableIds = array_keys(array_filter($residual));
        if ($remainingChargeableIds !== []) {
            $touchesVoidedHistory = Invoice::query()
                ->where('status', 'voided')
                ->whereNull('superseded_by_invoice_id')
                ->when($session !== null, fn ($q) => $q->where('table_session_id', $session->id))
                ->when($session === null && $order !== null, fn ($q) => $q->where('order_id', $order->id))
                ->whereHas('lines', fn ($q) => $q->whereIn('order_item_id', $remainingChargeableIds))
                ->exists();
            if ($touchesVoidedHistory) {
                return null;
            }
        }

        // Zero-price items not copied above remain billable
        // exactly once (QA round 5 P2): a complimentary line
        // whose historical invoice did not match — e.g. grouped
        // with a since-cancelled order — is still eligible on
        // its active order and must not be suppressed by the
        // unmatched-history filter. Copied zero lines are
        // dropped below via $copiedItemIds, and residual
        // billing already excludes zero lines covered by a
        // live invoice, so retention cannot duplicate.
        $remainingItems = $items
            ->filter(function (OrderItem $item) use ($residual) {
                if ((int) $item->line_total_minor > 0) {
                    return ($residual[(int) $item->id] ?? 0) > 0;
                }

                return true;
            })
            ->map(function (OrderItem $item) use ($residual) {
                if ((int) $item->line_total_minor > 0) {
                    $clone = clone $item;
                    $clone->line_total_minor = $residual[(int) $item->id];

                    return $clone;
                }

                return $item;
            })
            ->values();

        // Copied zero lines are in $items at zero but must not
        // reappear as remaining; drop any zero item copied above.
        $remainingItems = $remainingItems
            ->reject(fn (OrderItem $item) => (int) $item->line_total_minor === 0 && isset($copiedItemIds[(int) $item->id]))
            ->values();

        return [$matched, $remainingItems];
    }

    /**
     * Exact copies of voided invoices: identical components and
     * lines, no recomputation.
     *
     * @param  array<int, Invoice>  $matched
     * @return array<int, Invoice>
     */
    private function copyVoidedInvoices(Branch $branch, array $matched, ?TableSession $session, ?Order $order, ?string $customerLabel): array
    {
        $invoices = [];
        foreach ($matched as $voidedInvoice) {
            $totals = [
                'subtotal' => (int) $voidedInvoice->subtotal_minor,
                'discount' => (int) $voidedInvoice->discount_minor,
                'service' => (int) $voidedInvoice->service_charge_minor,
                'vat' => (int) $voidedInvoice->vat_minor,
                'delivery' => (int) $voidedInvoice->delivery_fee_minor,
                'total' => (int) $voidedInvoice->total_minor,
                'loyalty_points' => 0,
                'loyalty_discount' => 0,
                // Attribution is part of the snapshot (QA round 4
                // P1-4): the reissue earns/reverses for the same
                // customer as the voided original.
                'loyalty_customer_id' => $voidedInvoice->loyalty_customer_id,
                // Tax/service metadata is historical too: a
                // settings change between void and reissue must
                // not rewrite the receipt's stated rates.
                'vat_rate_snapshot' => $voidedInvoice->vat_rate_snapshot,
                'vat_mode_snapshot' => $voidedInvoice->vat_mode_snapshot,
                'service_charge_rate_snapshot' => $voidedInvoice->service_charge_rate_snapshot,
                'tenant_name_snapshot' => $voidedInvoice->tenant_name_snapshot,
                'branch_name_snapshot' => $voidedInvoice->branch_name_snapshot,
                'currency_snapshot' => $voidedInvoice->currency_snapshot,
                'receipt_footer_snapshot' => $voidedInvoice->receipt_footer_snapshot,
            ];
            $invoice = $this->createInvoiceRow(
                $branch, $totals, $totals['total'], $session, $order,
                $customerLabel ?? 'Reissued after void of invoice #'.$voidedInvoice->invoice_no,
            );
            foreach ($voidedInvoice->lines()->orderBy('id')->get() as $line) {
                $invoice->lines()->create([
                    'tenant_id' => $invoice->tenant_id,
                    'order_item_id' => $line->order_item_id,
                    'description_snapshot' => $line->description_snapshot,
                    'modifiers_snapshot' => $line->modifiers_snapshot,
                    'qty' => $line->qty,
                    'unit_price_minor' => $line->unit_price_minor,
                    'line_total_minor' => $line->line_total_minor,
                    'discount_minor' => $line->discount_minor,
                    'vat_minor' => $line->vat_minor,
                ]);
            }
            $voidedInvoice->forceFill(['superseded_by_invoice_id' => $invoice->id])->save();
            $this->outbox->record('invoice.reissued', 'invoice', (string) $invoice->id, [
                'voided_invoice_id' => $voidedInvoice->id,
            ]);
            $invoices[] = $invoice->fresh('lines');
        }

        return $invoices;
    }

    /** Append new complimentary zero-price lines to an invoice. */
    private function appendZeroLines(Invoice $invoice, $zeroItems): void
    {
        foreach (collect($zeroItems) as $item) {
            if ((int) $item->line_total_minor !== 0) {
                continue;
            }
            $invoice->lines()->create([
                'tenant_id' => $invoice->tenant_id,
                'order_item_id' => $item->id,
                'description_snapshot' => $item->name_snapshot_en,
                'modifiers_snapshot' => $item->modifiers->map(fn ($m) => [
                    'name_en' => $m->name_snapshot,
                    'name_bn' => $m->name_snapshot_bn,
                    'price_delta_minor' => $m->price_delta_minor_snapshot,
                ])->values()->all() ?: null,
                'qty' => $item->qty,
                'unit_price_minor' => $item->unit_price_minor_snapshot,
                'line_total_minor' => 0,
                'discount_minor' => 0,
                'vat_minor' => 0,
            ]);
        }
    }

    /**
     * Money math (spec 9): discount first (largest-remainder across
     * lines), service charge on the discounted subtotal, VAT exclusive
     * added on (discounted + service) or inclusive extracted for
     * reporting. Half-up rounding at percentage points only.
     *
     * @return array{subtotal: int, discount: int, service: int, vat: int, total: int, line_discounts: array<int, int>, line_vats: array<int, int>}
     */
    private function computeTotals($items, ?int $discountBp, ?int $discountMinor, int $deliveryFeeMinor = 0): array
    {
        $subtotal = (int) $items->sum('line_total_minor');
        $discount = $discountMinor ?? ($discountBp ? Money::of($subtotal)->percentage($discountBp)->minor : 0);
        $discount = min($discount, $subtotal);

        $lineDiscounts = Money::of($discount)->allocate($items->pluck('line_total_minor')->all());
        $discounted = $subtotal - $discount;
        $service = Money::of($discounted)->percentage($this->settings->serviceChargeBp())->minor;

        $vatRate = $this->settings->vatRateBp();
        if ($this->settings->vatMode() === 'inclusive') {
            $total = $discounted + $service;
            $vat = Money::of($total)->extractVat($vatRate)->minor;
        } else {
            $vat = Money::of($discounted + $service)->percentage($vatRate)->minor;
            $total = $discounted + $service + $vat;
        }

        $lineVats = Money::of($vat)->allocate($items->pluck('line_total_minor')->all());

        // Delivery fee is added after tax/service: it is a pass-through
        // charge, not part of the taxable food total (P2C-02).
        $total += $deliveryFeeMinor;

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'service' => $service,
            'vat' => $vat,
            'delivery' => $deliveryFeeMinor,
            'total' => $total,
            'line_discounts' => array_map(fn (Money $m) => $m->minor, $lineDiscounts),
            'line_vats' => array_map(fn (Money $m) => $m->minor, $lineVats),
        ];
    }

    private function issueInvoice(Branch $branch, $items, ?int $discountBp, ?int $discountMinor, ?TableSession $session, ?Order $order, ?string $customerLabel, int $deliveryFeeMinor = 0, int $loyaltyPoints = 0, ?Customer $loyaltyCustomer = null): Invoice
    {
        $loyalty = app(LoyaltyService::class);
        // Resolve the percentage discount here so it combines with
        // (instead of being shadowed by) the loyalty discount.
        $subtotal = (int) collect($items)->sum('line_total_minor');
        $baseDiscount = $discountMinor ?? ($discountBp ? Money::of($subtotal)->percentage($discountBp)->minor : 0);
        // Spend only the point blocks the remaining discount room
        // can absorb; unabsorbed points stay with the customer.
        $room = max(0, $subtotal - min($baseDiscount, $subtotal));
        $plan = $loyalty->planRedemption($loyaltyPoints, $room);
        $totals = $this->computeTotals($items, null, $baseDiscount + $plan['discount'], $deliveryFeeMinor);
        $totals['loyalty_discount'] = $plan['discount'];
        $totals['loyalty_points'] = $plan['points'];
        $totals['loyalty_customer_id'] = $loyaltyCustomer?->id;

        return $this->issueInvoiceWithTotals($branch, $items, $totals, $session, $order, $customerLabel);
    }

    private function issueInvoiceWithTotals(Branch $branch, $items, array $totals, ?TableSession $session, ?Order $order, ?string $customerLabel): Invoice
    {
        return DB::transaction(function () use ($branch, $items, $totals, $session, $order, $customerLabel) {
            $invoice = $this->createInvoiceRow($branch, $totals, $totals['total'], $session, $order, $customerLabel);
            $this->writeLines($invoice, $items, $totals);

            if (($totals['loyalty_points'] ?? 0) > 0) {
                $customer = $invoice->loyaltyCustomer();
                if ($customer === null) {
                    throw ValidationException::withMessages(['loyalty_points' => 'Loyalty redemption needs a customer account on this bill.']);
                }
                app(LoyaltyService::class)->redeem($customer, $invoice, (int) $totals['loyalty_points']);
            }

            return $invoice->fresh('lines');
        });
    }

    /**
     * Lines for one even-split share: every item appears with its
     * allocated money share; line discounts and VAT are allocated
     * within the share so they sum to the share's components.
     */
    private function writeSplitLines(Invoice $invoice, $items, array $lineShares, int $part, array $partTotals): void
    {
        $shares = [];
        foreach ($items->values() as $i => $item) {
            $shares[$i] = $lineShares[$i][$part];
        }
        $lineDiscounts = Money::of($partTotals['discount'])->allocate($shares);
        $lineVats = Money::of($partTotals['vat'])->allocate($shares);

        foreach ($items->values() as $i => $item) {
            $invoice->lines()->create([
                'tenant_id' => $invoice->tenant_id,
                'order_item_id' => $item->id,
                'description_snapshot' => $item->name_snapshot_en,
                'modifiers_snapshot' => $item->modifiers->map(fn ($m) => [
                    'name_en' => $m->name_snapshot,
                    'name_bn' => $m->name_snapshot_bn,
                    'price_delta_minor' => $m->price_delta_minor_snapshot,
                ])->values()->all() ?: null,
                'qty' => $item->qty,
                'unit_price_minor' => $item->unit_price_minor_snapshot,
                'line_total_minor' => $shares[$i],
                'discount_minor' => $lineDiscounts[$i]->minor,
                'vat_minor' => $lineVats[$i]->minor,
            ]);
        }
    }

    private function createInvoiceRow(Branch $branch, array $totals, int $totalMinor, ?TableSession $session, ?Order $order, ?string $customerLabel): Invoice
    {
        $businessDate = BusinessDate::forBranch($branch);
        $tenant = Tenant::findOrFail($branch->tenant_id);

        // Sequential per branch per business date; lock the branch row so
        // concurrent issuance cannot reuse a number.
        Branch::query()->lockForUpdate()->findOrFail($branch->id);
        $nextNo = (int) Invoice::query()
            ->where('branch_id', $branch->id)
            ->whereDate('business_date', $businessDate)
            ->max('invoice_no') + 1;

        return Invoice::create([
            'tenant_id' => $branch->tenant_id,
            'branch_id' => $branch->id,
            'table_session_id' => $session?->id,
            'order_id' => $order?->id,
            'loyalty_customer_id' => $totals['loyalty_customer_id'] ?? null,
            'business_date' => $businessDate,
            'invoice_no' => $nextNo,
            // A zero-total invoice (full discount) is settled at issue.
            'status' => $totalMinor === 0 ? 'paid' : 'issued',
            'subtotal_minor' => $totals['subtotal'],
            'discount_minor' => $totals['discount'],
            'service_charge_minor' => $totals['service'],
            'vat_minor' => $totals['vat'],
            'delivery_fee_minor' => $totals['delivery'] ?? 0,
            'loyalty_points_redeemed' => $totals['loyalty_points'] ?? 0,
            'loyalty_discount_minor' => $totals['loyalty_discount'] ?? 0,
            'total_minor' => $totalMinor,
            'paid_minor_cache' => 0,
            'balance_minor_cache' => $totalMinor,
            'issued_at' => now(),
            'tenant_name_snapshot' => $totals['tenant_name_snapshot'] ?? $tenant->name,
            'branch_name_snapshot' => $totals['branch_name_snapshot'] ?? $branch->name,
            'currency_snapshot' => $totals['currency_snapshot'] ?? 'BDT',
            'vat_rate_snapshot' => $totals['vat_rate_snapshot'] ?? $this->settings->vatRateBp(),
            'vat_mode_snapshot' => $totals['vat_mode_snapshot'] ?? $this->settings->vatMode(),
            'service_charge_rate_snapshot' => $totals['service_charge_rate_snapshot'] ?? $this->settings->serviceChargeBp(),
            'customer_label_snapshot' => $customerLabel,
            'receipt_footer_snapshot' => array_key_exists('receipt_footer_snapshot', $totals) ? $totals['receipt_footer_snapshot'] : $this->settings->receiptFooter(),
        ]);
    }

    private function writeLines(Invoice $invoice, $items, array $totals): void
    {
        $lineDiscounts = Money::of($totals['discount'])->allocate($items->pluck('line_total_minor')->all());
        $lineVats = Money::of($totals['vat'])->allocate($items->pluck('line_total_minor')->all());

        foreach ($items->values() as $i => $item) {
            $invoice->lines()->create([
                'tenant_id' => $invoice->tenant_id,
                'order_item_id' => $item->id,
                'description_snapshot' => $item->name_snapshot_en,
                'modifiers_snapshot' => $item->modifiers->map(fn ($m) => [
                    'name_en' => $m->name_snapshot,
                    'name_bn' => $m->name_snapshot_bn,
                    'price_delta_minor' => $m->price_delta_minor_snapshot,
                ])->values()->all() ?: null,
                'qty' => $item->qty,
                'unit_price_minor' => $item->unit_price_minor_snapshot,
                'line_total_minor' => $item->line_total_minor,
                'discount_minor' => $totals['line_discounts'][$i] ?? $lineDiscounts[$i]->minor,
                'vat_minor' => $totals['line_vats'][$i] ?? $lineVats[$i]->minor,
            ]);
        }
    }

    /**
     * Splits must not bypass policy A (QA round 4 P1-3): when
     * part of the residual is an unresolved historical (voided,
     * non-superseded) partition, splitting would reprice it and
     * could revert the approved ৳557.86 example to ৳573.30.
     * Block with a clear cashier instruction instead.
     */
    private function guardSplitHistorical($items, TableSession $session, ?int $discountBp = null, ?int $discountMinor = null): void
    {
        if ($discountBp === null && $discountMinor === null && $this->matchVoidedPartition($items, $session, null) !== null) {
            throw ValidationException::withMessages(['split' => 'This bill contains a historical reissue share that must keep its original discount. Issue the normal bill first (historical share + new items), then collect each invoice; splitting is not available for historical residuals.']);
        }
        $this->guardUnmatchedHistoricalDiscount($items, $session, null, $discountBp, $discountMinor, 0, splitting: true);
    }

    /**
     * Unmatched historical fallback must not silently discard a
     * prior discount (QA round 4): when voided, non-superseded
     * history with a discount touches the residual but cannot be
     * copied exactly, blank billing stops and the cashier must
     * deliberately reprice with an explicit discount input
     * (explicit 0 included).
     */
    private function guardUnmatchedHistoricalDiscount($items, ?TableSession $session, ?Order $order, ?int $discountBp, ?int $discountMinor, int $loyaltyPoints, bool $splitting = false): void
    {
        if ($discountBp !== null || $discountMinor !== null || $loyaltyPoints > 0) {
            return;
        }
        $itemIds = collect($items)->pluck('id')->all();
        if ($itemIds === []) {
            return;
        }
        $discountedHistory = Invoice::query()
            ->where('status', 'voided')
            ->whereNull('superseded_by_invoice_id')
            ->where('discount_minor', '>', 0)
            ->when($session !== null, fn ($q) => $q->where('table_session_id', $session->id))
            ->when($session === null && $order !== null, fn ($q) => $q->where('order_id', $order->id))
            ->whereHas('lines', fn ($q) => $q->whereIn('order_item_id', $itemIds))
            ->exists();
        if ($discountedHistory) {
            throw ValidationException::withMessages(['discount' => $splitting
                ? 'This bill has a historical discount that splitting cannot preserve. Issue the normal bill first, or enter an explicit discount to reprice deliberately.'
                : 'A previous voided bill for these items had a discount that cannot be reissued exactly. Enter an explicit discount percentage (0 to reprice without discount) to continue.']);
        }
    }

    /**
     * Lineage (QA round 4 P1-3, round 5 P1-2): ordinary
     * issuance that reprices residual touching voided history
     * supersedes that history, so a later blank reissue copies
     * the latest applicable snapshot and never resurrects an
     * obsolete discount.
     *
     * Partial supersession is BLOCKED, not component-tracked:
     * if a voided invoice also covers still-billable items
     * outside this repricing (order A repriced alone while
     * order B's discounted share remains), marking the whole
     * invoice superseded would silently strip B's discount.
     * The cashier must either bill blank (preserving the whole
     * historical deal) or deliberately reprice the whole
     * affected partition in one action. Lines whose items are
     * voided/cancelled or already covered by a live invoice
     * are not eligible remnants and do not block.
     */
    private function supersedeVoidedHistory($items, ?TableSession $session, ?Order $order, Invoice $replacement): void
    {
        $items = collect($items);
        $itemIds = $items->pluck('id')->all();
        if ($itemIds === []) {
            return;
        }
        $billed = $items->mapWithKeys(fn (OrderItem $item) => [(int) $item->id => (int) $item->line_total_minor])->all();

        $voided = Invoice::query()
            ->where('status', 'voided')
            ->whereNull('superseded_by_invoice_id')
            ->when($session !== null, fn ($q) => $q->where('table_session_id', $session->id))
            ->when($session === null && $order !== null, fn ($q) => $q->where('order_id', $order->id))
            ->whereHas('lines', fn ($q) => $q->whereIn('order_item_id', $itemIds))
            ->lockForUpdate()
            ->get();

        foreach ($voided as $invoice) {
            foreach ($invoice->lines()->get() as $line) {
                $itemId = (int) $line->order_item_id;
                if (array_key_exists($itemId, $billed) && $billed[$itemId] >= (int) $line->line_total_minor) {
                    continue;
                }
                $orderItem = OrderItem::query()->find($itemId);
                if ($orderItem === null || $orderItem->voided_at !== null
                    || $orderItem->order()->value('order_status') === 'cancelled') {
                    continue;
                }
                $liveCovered = (int) InvoiceLine::query()
                    ->where('order_item_id', $itemId)
                    ->whereHas('invoice', fn ($q) => $q->where('status', '!=', 'voided'))
                    ->sum('line_total_minor');
                $eligibleRemnant = (int) $orderItem->line_total_minor === 0
                    ? ! array_key_exists($itemId, $billed) && ! InvoiceLine::query()
                        ->where('order_item_id', $itemId)
                        ->whereHas('invoice', fn ($q) => $q->where('status', '!=', 'voided'))
                        ->exists()
                    : ((int) $orderItem->line_total_minor - $liveCovered - ($billed[$itemId] ?? 0)) > 0;
                // Only a remnant carrying actual discount value
                // blocks: an untouched complimentary line loses
                // nothing when the chargeable part is repriced
                // (round-2 sibling behaviour preserved).
                if ($eligibleRemnant && (int) $line->discount_minor > 0) {
                    throw ValidationException::withMessages(['discount' => 'This reprice covers only part of a previous discounted bill; the rest would silently lose its discount. Bill the whole table/order without a discount change to preserve it, or reprice the whole affected bill in one action.']);
                }
            }
        }

        $voided->each(fn (Invoice $invoice) => $invoice->forceFill(['superseded_by_invoice_id' => $replacement->id])->save());
    }

    /**
     * Refresh aggregate order payment caches after issuance,
     * void and reissue (QA round 5 P2) — not only after
     * payments/refunds — so a zero-total paid invoice or a
     * void is reflected immediately. Order rows lock in ID
     * order (deterministic hierarchy).
     *
     * @param  array<int, Invoice>  $invoices
     */
    private function refreshOrderCaches(array $invoices): void
    {
        $orderIds = collect($invoices)
            ->flatMap(fn (Invoice $invoice) => collect([$invoice->order_id])
                ->merge($invoice->lines()->join('order_items', 'order_items.id', '=', 'invoice_lines.order_item_id')->pluck('order_items.order_id')))
            ->filter()->unique()->sort()->values();
        foreach ($orderIds as $orderId) {
            $order = Order::query()->lockForUpdate()->find($orderId);
            $order?->refreshPaymentStatusCache();
        }
    }

    private function openCashSessionFor(Branch $branch)
    {
        // Lock the open session row (QA round 4): closeRegister
        // holds this lock while computing expected cash, so a
        // cash payment/refund either lands before the close-out
        // total or sees the session closed and is rejected —
        // never in between.
        $session = CashRegisterSession::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('status', 'open')
            ->latest('id')
            ->lockForUpdate()
            ->first();

        if (! $session) {
            throw ValidationException::withMessages(['cash' => 'No open cash register session for this branch. Open the register first.']);
        }

        return $session;
    }
}
