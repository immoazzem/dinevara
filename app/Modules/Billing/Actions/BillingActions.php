<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Models\CashRegisterSession;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Models\Refund;
use App\Modules\Billing\Services\BillingSettings;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Platform\Models\Tenant;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\OutboxRecorder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Billing engine (spec 8.4/8.5/9): invoices from billable order lines,
 * VAT/service/discount math in integer paisa, split strategies, payment
 * allocations validated transactionally, refunds by reversal.
 */
class BillingActions
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly OutboxRecorder $outbox,
    ) {}

    /**
     * Issue one invoice for all billable (non-voided, not yet invoiced)
     * lines of a table session.
     */
    public function issueForSession(TableSession $session, ?int $discountBp = null, ?int $discountMinor = null, ?string $customerLabel = null): Invoice
    {
        $items = $this->billableItemsForSession($session);
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['session' => 'No billable items on this session.']);
        }

        return $this->issueInvoice($session->branch()->firstOrFail(), $items, $discountBp, $discountMinor, $session, null, $customerLabel);
    }

    /** Issue an invoice for a single order (takeaway / counter sale). */
    public function issueForOrder(Order $order, ?int $discountBp = null, ?int $discountMinor = null, ?string $customerLabel = null): Invoice
    {
        $items = $order->items()->whereNull('voided_at')->get()
            ->reject(fn (OrderItem $i) => $this->itemAlreadyInvoiced($i));
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['order' => 'No billable items on this order.']);
        }

        return $this->issueInvoice($order->branch()->firstOrFail(), $items, $discountBp, $discountMinor, $order->tableSession()->first(), $order, $customerLabel);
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

        $items = $this->billableItemsForSession($session);
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['session' => 'No billable items on this session.']);
        }

        $branch = $session->branch()->firstOrFail();
        $totals = $this->computeTotals($items, $discountBp, $discountMinor);
        $shares = Money::of($totals['total'])->splitEvenly($parts);

        return DB::transaction(function () use ($branch, $items, $totals, $shares, $session, $parts) {
            $invoices = [];
            foreach ($shares as $i => $share) {
                $invoice = $this->createInvoiceRow($branch, $totals, $share->minor, $session, null, 'Split '.($i + 1).' of '.$parts);
                if ($i === 0) {
                    $this->writeLines($invoice, $items, $totals);
                } else {
                    $invoice->lines()->create([
                        'tenant_id' => $branch->tenant_id,
                        'description_snapshot' => 'Split share '.($i + 1).' of '.$parts,
                        'qty' => 1,
                        'unit_price_minor' => $share->minor,
                        'line_total_minor' => $share->minor,
                    ]);
                }
                $invoices[] = $invoice;
            }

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
        $items = $this->billableItemsForSession($session)->keyBy('id');
        $grouped = collect($groups)->flatten();

        if ($grouped->count() !== $items->count() || $grouped->diff($items->keys())->isNotEmpty()) {
            throw ValidationException::withMessages(['groups' => 'Split groups must cover every billable item exactly once.']);
        }

        $branch = $session->branch()->firstOrFail();

        return DB::transaction(function () use ($branch, $items, $groups, $discountBp, $discountMinor, $session) {
            $invoices = [];
            foreach ($groups as $group) {
                $groupItems = collect($group)->map(fn ($id) => $items[$id]);
                $invoices[] = $this->issueInvoice($branch, $groupItems, $discountBp, $discountMinor, $session, null, null);
            }

            return $invoices;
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
        if (! in_array($method, Payment::METHODS, true)) {
            throw ValidationException::withMessages(['method' => 'Unknown payment method.']);
        }
        if ($amountMinor < 1 || $allocations === []) {
            throw ValidationException::withMessages(['amount' => 'Payment needs an amount and at least one allocation.']);
        }
        if (array_sum($allocations) > $amountMinor) {
            throw ValidationException::withMessages(['allocations' => 'Allocations exceed the payment amount.']);
        }

        $existing = Payment::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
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
                    $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoiceId);
                    if ($invoice->status === 'voided') {
                        throw ValidationException::withMessages(['allocations' => "Invoice #{$invoice->invoice_no} is voided."]);
                    }
                    if ($allocAmount > $invoice->balance_minor_cache) {
                        throw ValidationException::withMessages(['allocations' => "Allocation exceeds balance of invoice #{$invoice->invoice_no}."]);
                    }

                    $payment->allocations()->create([
                        'tenant_id' => $branch->tenant_id,
                        'invoice_id' => $invoice->id,
                        'amount_minor' => $allocAmount,
                        'allocated_at' => now(),
                        'idempotency_key' => $idempotencyKey.':'.$invoice->id,
                    ]);
                    $invoice->refreshPaymentCache();
                }

                $this->outbox->record('payment.captured', 'payment', (string) $payment->id, [
                    'method' => $method,
                    'amount_minor' => $amountMinor,
                ]);

                return $payment->fresh('allocations');
            });
        } catch (QueryException $e) {
            $winner = Payment::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($winner) {
                return $winner;
            }
            throw $e;
        }
    }

    public function voidInvoice(Invoice $invoice, string $reason, TenantMembership $actor): Invoice
    {
        return DB::transaction(function () use ($invoice, $reason, $actor) {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status === 'voided') {
                throw ValidationException::withMessages(['invoice' => 'Invoice is already voided.']);
            }
            if ($locked->paid_minor_cache > 0) {
                throw ValidationException::withMessages(['invoice' => 'A paid invoice cannot be voided; refund it instead.']);
            }

            $locked->forceFill(['status' => 'voided', 'voided_at' => now(), 'void_reason' => $reason, 'version' => $locked->version + 1])->save();
            $this->outbox->record('invoice.voided', 'invoice', (string) $locked->id, ['reason' => $reason, 'by' => $actor->id]);

            return $locked;
        });
    }

    public function requestRefund(Payment $payment, Invoice $invoice, int $amountMinor, string $reasonCode, string $idempotencyKey): Refund
    {
        $existing = Refund::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($payment, $invoice, $amountMinor, $reasonCode, $idempotencyKey) {
            $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $allocated = (int) $lockedInvoice->allocations()->where('payment_id', $payment->id)->sum('amount_minor');
            $alreadyRefunded = (int) $lockedInvoice->refunds()->where('payment_id', $payment->id)->whereIn('status', ['requested', 'approved', 'paid'])->sum('amount_minor');

            if ($amountMinor < 1 || $amountMinor > $allocated - $alreadyRefunded) {
                throw ValidationException::withMessages(['amount' => 'Refund exceeds the refundable amount for this payment.']);
            }

            return Refund::create([
                'tenant_id' => $payment->tenant_id,
                'branch_id' => $payment->branch_id,
                'payment_id' => $payment->id,
                'invoice_id' => $invoice->id,
                'amount_minor' => $amountMinor,
                'reason_code' => $reasonCode,
                'status' => 'requested',
                'idempotency_key' => $idempotencyKey,
                'original_payment_amount_snapshot' => $payment->amount_minor,
                'original_invoice_total_snapshot' => $lockedInvoice->total_minor,
            ]);
        });
    }

    public function approveRefund(Refund $refund, TenantMembership $approver): Refund
    {
        if (! in_array($approver->role, ['owner', 'manager'], true)) {
            throw ValidationException::withMessages(['approver' => 'Only owner or manager can approve refunds.']);
        }

        return DB::transaction(function () use ($refund, $approver) {
            $locked = Refund::query()->lockForUpdate()->findOrFail($refund->id);
            if ($locked->status !== 'requested') {
                throw ValidationException::withMessages(['refund' => 'Only a requested refund can be approved.']);
            }
            $locked->forceFill(['status' => 'approved', 'approved_by_membership_id' => $approver->id])->save();

            return $locked;
        });
    }

    /**
     * Pay an approved refund. A cash refund attaches to the open cash
     * session and is counted exactly once in reconciliation — as a paid
     * cash refund by refund ID, never as a cash movement (spec 8.4/8.5).
     */
    public function payRefund(Refund $refund): Refund
    {
        return DB::transaction(function () use ($refund) {
            $locked = Refund::query()->lockForUpdate()->findOrFail($refund->id);
            if ($locked->status !== 'approved') {
                throw ValidationException::withMessages(['refund' => 'Only an approved refund can be paid.']);
            }

            $payment = $locked->payment()->firstOrFail();
            $cashSessionId = null;
            if ($payment->method === 'cash') {
                $cashSessionId = $this->openCashSessionFor($payment->branch()->firstOrFail())->id;
            }

            $locked->forceFill(['status' => 'paid', 'paid_at' => now(), 'cash_register_session_id' => $cashSessionId])->save();
            $locked->invoice()->firstOrFail()->refreshPaymentCache();
            $this->outbox->record('refund.paid', 'refund', (string) $locked->id, ['amount_minor' => $locked->amount_minor]);

            return $locked;
        });
    }

    // --- internals ---

    private function billableItemsForSession(TableSession $session)
    {
        return OrderItem::query()
            ->whereIn('order_id', $session->orders()->select('id'))
            ->whereNull('voided_at')
            ->get()
            ->reject(fn (OrderItem $i) => $this->itemAlreadyInvoiced($i));
    }

    private function itemAlreadyInvoiced(OrderItem $item): bool
    {
        return $item->newQuery()
            ->whereKey($item->id)
            ->whereHas('invoiceLines', fn ($q) => $q->whereHas('invoice', fn ($q2) => $q2->where('status', '!=', 'voided')))
            ->exists();
    }

    /**
     * Money math (spec 9): discount first (largest-remainder across
     * lines), service charge on the discounted subtotal, VAT exclusive
     * added on (discounted + service) or inclusive extracted for
     * reporting. Half-up rounding at percentage points only.
     *
     * @return array{subtotal: int, discount: int, service: int, vat: int, total: int, line_discounts: array<int, int>, line_vats: array<int, int>}
     */
    private function computeTotals($items, ?int $discountBp, ?int $discountMinor): array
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

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'service' => $service,
            'vat' => $vat,
            'total' => $total,
            'line_discounts' => array_map(fn (Money $m) => $m->minor, $lineDiscounts),
            'line_vats' => array_map(fn (Money $m) => $m->minor, $lineVats),
        ];
    }

    private function issueInvoice(Branch $branch, $items, ?int $discountBp, ?int $discountMinor, ?TableSession $session, ?Order $order, ?string $customerLabel): Invoice
    {
        $totals = $this->computeTotals($items, $discountBp, $discountMinor);

        return DB::transaction(function () use ($branch, $items, $totals, $session, $order, $customerLabel) {
            $invoice = $this->createInvoiceRow($branch, $totals, $totals['total'], $session, $order, $customerLabel);
            $this->writeLines($invoice, $items, $totals);

            return $invoice->fresh('lines');
        });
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
            'business_date' => $businessDate,
            'invoice_no' => $nextNo,
            'status' => 'issued',
            'subtotal_minor' => $totals['subtotal'],
            'discount_minor' => $totals['discount'],
            'service_charge_minor' => $totals['service'],
            'vat_minor' => $totals['vat'],
            'total_minor' => $totalMinor,
            'paid_minor_cache' => 0,
            'balance_minor_cache' => $totalMinor,
            'issued_at' => now(),
            'tenant_name_snapshot' => $tenant->name,
            'branch_name_snapshot' => $branch->name,
            'currency_snapshot' => 'BDT',
            'vat_rate_snapshot' => $this->settings->vatRateBp(),
            'vat_mode_snapshot' => $this->settings->vatMode(),
            'service_charge_rate_snapshot' => $this->settings->serviceChargeBp(),
            'customer_label_snapshot' => $customerLabel,
            'receipt_footer_snapshot' => $this->settings->receiptFooter(),
        ]);
    }

    private function writeLines(Invoice $invoice, $items, array $totals): void
    {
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
                'discount_minor' => $totals['line_discounts'][$i] ?? 0,
                'vat_minor' => $totals['line_vats'][$i] ?? 0,
            ]);
        }
    }

    private function openCashSessionFor(Branch $branch)
    {
        $session = CashRegisterSession::query()
            ->where('branch_id', $branch->id)
            ->where('status', 'open')
            ->latest('id')
            ->first();

        if (! $session) {
            throw ValidationException::withMessages(['cash' => 'No open cash register session for this branch. Open the register first.']);
        }

        return $session;
    }
}
