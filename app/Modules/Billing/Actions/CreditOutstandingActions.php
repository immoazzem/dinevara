<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Models\CreditLedgerEntry;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\OutstandingFollowup;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Models\PaymentAllocation;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Modules\Ordering\Models\Order;
use App\Support\BusinessDate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * P3-04b advanced billing depth (plan 7): customer credit
 * ledger and outstanding follow-ups / write-off, on preserved
 * v1 semantics. Used by BillingActions; $this->outbox is the
 * shared OutboxRecorder.
 *
 * Lock order follows the established hierarchy exactly:
 * payment -> invoices ID order -> orders ID order -> branch
 * -> customer -> ledger/follow-up row. recordPayment locks
 * cash session -> invoices -> orders -> branch -> customers,
 * so taking customer (or the ledger insert's branch FK)
 * before order/branch deadlocked against a sibling-invoice
 * payment on the same order/customer. The customer row
 * serialises every credit balance derivation; parent rows
 * are locked before ledger inserts so implicit FK KEY SHARE
 * locks never invert the hierarchy.
 */
trait CreditOutstandingActions
{
    /**
     * Grant refundable credit (credit note, or the unallocated
     * remainder of a captured overpayment). Owner/manager only
     * (billing.credits.manage, plan 10.4), branch-pinned,
     * idempotent per tenant key with payload-hash conflict.
     */
    public function grantCustomerCredit(TenantMembership $actor, Branch $branch, Customer $customer, int $amountMinor, string $reason, string $idempotencyKey, ?Payment $sourcePayment = null): CreditLedgerEntry
    {
        $reason = trim($reason);
        $idempotencyKey = trim($idempotencyKey);
        $this->assertExternalBillingKey($idempotencyKey);
        if ($amountMinor < 1 || $reason === '' || $idempotencyKey === '') {
            throw ValidationException::withMessages(['amount' => 'A credit grant needs a positive amount, a reason and an idempotency key.']);
        }
        if ((int) $customer->tenant_id !== (int) $branch->tenant_id) {
            throw ValidationException::withMessages(['customer' => 'Customer belongs to another restaurant.']);
        }
        $this->assertRefundTenantContext((int) $branch->tenant_id);
        $this->freshBillingActor($actor, (int) $branch->tenant_id, (int) $branch->id, 'billing.credits.manage');
        $payloadHash = $this->creditPayloadHash(['grant', $branch->id, $customer->id, $amountMinor, $reason, $sourcePayment?->id]);

        try {
            return DB::transaction(function () use ($actor, $branch, $customer, $amountMinor, $reason, $idempotencyKey, $sourcePayment, $payloadHash) {
                $this->lockBillingIdentityGate((int) $branch->tenant_id, $idempotencyKey);
                $this->assertBillingIdentityFree((int) $branch->tenant_id, $idempotencyKey, 'credit');
                $lockedPayment = null;
                $sourceInvoices = collect();
                if ($sourcePayment !== null) {
                    $lockedPayment = Payment::withoutTenantScope()->lockForUpdate()->findOrFail($sourcePayment->id);
                    if ((int) $lockedPayment->tenant_id !== (int) $branch->tenant_id
                        || (int) $lockedPayment->branch_id !== (int) $branch->id
                        || $lockedPayment->status !== 'captured') {
                        throw ValidationException::withMessages(['payment' => 'Overpayment credit needs a captured payment at this branch.']);
                    }
                    $sourceInvoiceIds = PaymentAllocation::withoutTenantScope()
                        ->where('tenant_id', $branch->tenant_id)
                        ->where('payment_id', $lockedPayment->id)
                        ->orderBy('invoice_id')->pluck('invoice_id')->unique()->values();
                    foreach ($sourceInvoiceIds as $sourceInvoiceId) {
                        $sourceInvoices->push(Invoice::withoutTenantScope()->lockForUpdate()->findOrFail($sourceInvoiceId));
                    }
                    $this->lockInvoiceOrders($sourceInvoices);
                }
                Branch::withoutTenantScope()->lockForUpdate()->findOrFail($branch->id);
                $lockedCustomer = Customer::withoutTenantScope()->lockForUpdate()->findOrFail($customer->id);
                if ((int) $lockedCustomer->tenant_id !== (int) $branch->tenant_id) {
                    throw ValidationException::withMessages(['customer' => 'Customer belongs to another restaurant.']);
                }
                $freshActor = $this->freshBillingActor($actor, (int) $branch->tenant_id, (int) $branch->id, 'billing.credits.manage');

                $existing = $this->creditReplay((int) $branch->tenant_id, $idempotencyKey, $payloadHash);
                if ($existing) {
                    return $existing;
                }

                if ($lockedPayment !== null) {
                    // The recipient is bound to the payment: the
                    // unallocated remainder belongs to the sole
                    // customer behind its allocated invoices.
                    // No allocation, an unknown customer, or
                    // several customers means no single recipient
                    // exists and the grant is refused.
                    $recipientIds = $sourceInvoices
                        ->map(fn (Invoice $invoice) => $invoice->loyalty_customer_id ?? $invoice->customer()?->id);
                    // Any unknown recipient in the mix refuses the
                    // grant: filtering nulls out would let a known
                    // customer absorb an unknown guest's remainder.
                    if ($recipientIds->contains(null)
                        || $recipientIds->unique()->count() !== 1
                        || (int) $recipientIds->first() !== (int) $lockedCustomer->id) {
                        throw ValidationException::withMessages(['customer' => 'Overpayment credit can only go to the customer who made this payment.']);
                    }
                    // Refundable overpayment is exactly the part of
                    // the captured payment never allocated, minus
                    // credit already granted against it (net of
                    // grant reversals): credit cannot be minted
                    // beyond money actually held.
                    $allocated = (string) PaymentAllocation::withoutTenantScope()
                        ->where('tenant_id', $branch->tenant_id)
                        ->where('payment_id', $lockedPayment->id)
                        ->sum('amount_minor');
                    $granted = $this->netCreditGrantsForPayment((int) $branch->tenant_id, (int) $lockedPayment->id);
                    $available = bcsub(bcsub((string) $lockedPayment->amount_minor, $allocated), $granted);
                    if (bccomp((string) $amountMinor, $available) > 0) {
                        throw ValidationException::withMessages(['amount' => 'Credit exceeds the unallocated overpayment on this payment.']);
                    }
                }

                $entry = CreditLedgerEntry::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'customer_id' => $lockedCustomer->id,
                    'entry_type' => 'credit_grant',
                    'amount_minor' => $amountMinor,
                    'source_payment_id' => $lockedPayment?->id,
                    'reason' => $reason,
                    'actor_membership_id' => $freshActor->id,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                ]);
                $this->outbox->record('credit.granted', 'credit_ledger_entry', (string) $entry->id, [
                    'customer_id' => $lockedCustomer->id, 'amount_minor' => $amountMinor,
                ], (int) $branch->tenant_id);

                return $entry;
            });
        } catch (QueryException $e) {
            $winner = $this->creditReplay((int) $branch->tenant_id, $idempotencyKey, $payloadHash);
            if (! $winner) {
                throw $e;
            }

            return $winner;
        }
    }

    /**
     * Apply customer credit to one of that customer's invoices.
     * Allocation-like: it settles the collectible balance
     * without minting a cash payment or inflating the paid
     * cache, so gross payments / net collections and loyalty
     * stay reconcilable separately from credits (plan 7).
     */
    public function applyCustomerCredit(TenantMembership $actor, Customer $customer, Invoice $invoice, int $amountMinor, string $idempotencyKey): CreditLedgerEntry
    {
        $idempotencyKey = trim($idempotencyKey);
        $this->assertExternalBillingKey($idempotencyKey);

        return DB::transaction(function () use ($actor, $customer, $invoice, $amountMinor, $idempotencyKey) {
            $this->lockBillingIdentityGate((int) $invoice->tenant_id, $idempotencyKey);
            $this->assertBillingIdentityFree((int) $invoice->tenant_id, $idempotencyKey, 'credit');

            return $this->applyCustomerCreditInternal($actor, $customer, $invoice, $amountMinor, $idempotencyKey);
        });
    }

    /** Internal credit path for reserved multi-tender derived keys. */
    private function applyCustomerCreditInternal(TenantMembership $actor, Customer $customer, Invoice $invoice, int $amountMinor, string $idempotencyKey): CreditLedgerEntry
    {
        $idempotencyKey = trim($idempotencyKey);
        if ($amountMinor < 1 || $idempotencyKey === '') {
            throw ValidationException::withMessages(['amount' => 'A credit application needs a positive amount and an idempotency key.']);
        }
        if ((int) $customer->tenant_id !== (int) $invoice->tenant_id) {
            throw ValidationException::withMessages(['customer' => 'Customer belongs to another restaurant.']);
        }
        $this->assertRefundTenantContext((int) $invoice->tenant_id);
        $this->freshBillingActor($actor, (int) $invoice->tenant_id, (int) $invoice->branch_id, 'billing.credits.manage');
        $payloadHash = $this->creditPayloadHash(['apply', $customer->id, $invoice->id, $amountMinor]);

        try {
            return DB::transaction(function () use ($actor, $customer, $invoice, $amountMinor, $idempotencyKey, $payloadHash) {
                $lockedInvoice = $this->lockInvoiceHierarchy($invoice->id);
                $lockedCustomer = Customer::withoutTenantScope()->lockForUpdate()->findOrFail($customer->id);
                if ((int) $lockedCustomer->tenant_id !== (int) $lockedInvoice->tenant_id) {
                    throw ValidationException::withMessages(['customer' => 'Customer belongs to another restaurant.']);
                }
                $freshActor = $this->freshBillingActor($actor, (int) $lockedInvoice->tenant_id, (int) $lockedInvoice->branch_id, 'billing.credits.manage');

                $existing = $this->creditReplay((int) $lockedInvoice->tenant_id, $idempotencyKey, $payloadHash);
                if ($existing) {
                    return $existing;
                }
                if ($lockedInvoice->status === 'voided' || $lockedInvoice->balance_minor_cache < 1) {
                    throw ValidationException::withMessages(['invoice' => 'This invoice has no collectible balance for credit.']);
                }
                $invoiceCustomerId = $lockedInvoice->loyalty_customer_id ?? $lockedInvoice->customer()?->id;
                if ($invoiceCustomerId === null || (int) $invoiceCustomerId !== (int) $lockedCustomer->id) {
                    throw ValidationException::withMessages(['customer' => 'Credit can only settle an invoice belonging to that customer.']);
                }
                if ($amountMinor > $lockedInvoice->balance_minor_cache) {
                    throw ValidationException::withMessages(['amount' => 'Credit exceeds the invoice balance.']);
                }
                if (bccomp((string) $amountMinor, $this->derivedCreditBalance((int) $lockedInvoice->tenant_id, (int) $lockedCustomer->id)) > 0) {
                    throw ValidationException::withMessages(['amount' => 'Credit exceeds the customer credit balance.']);
                }

                $entry = CreditLedgerEntry::create([
                    'tenant_id' => $lockedInvoice->tenant_id,
                    'branch_id' => $lockedInvoice->branch_id,
                    'customer_id' => $lockedCustomer->id,
                    'entry_type' => 'credit_applied',
                    'amount_minor' => $amountMinor,
                    'invoice_id' => $lockedInvoice->id,
                    'actor_membership_id' => $freshActor->id,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                ]);
                $lockedInvoice->refreshPaymentCache();
                // Credit completing settlement earns loyalty on
                // the cash actually collected (paid cache),
                // never on the credit component.
                app(LoyaltyService::class)->earnForPaidInvoice($lockedInvoice->fresh());
                $this->outbox->record('credit.applied', 'credit_ledger_entry', (string) $entry->id, [
                    'customer_id' => $lockedCustomer->id, 'invoice_id' => $lockedInvoice->id, 'amount_minor' => $amountMinor,
                ], (int) $lockedInvoice->tenant_id);

                return $entry;
            });
        } catch (QueryException $e) {
            $winner = $this->creditReplay((int) $invoice->tenant_id, $idempotencyKey, $payloadHash);
            if (! $winner) {
                throw $e;
            }

            return $winner;
        }
    }

    /**
     * Reverse part or all of a grant/application by a new
     * entry. Reversals are themselves irreversible; a grant
     * reversal never takes the derived balance below zero, and
     * an application reversal reopens exactly that part of the
     * invoice balance.
     */
    public function reverseCustomerCredit(TenantMembership $actor, CreditLedgerEntry $entry, int $amountMinor, string $reason, string $idempotencyKey): CreditLedgerEntry
    {
        $reason = trim($reason);
        $idempotencyKey = trim($idempotencyKey);
        $this->assertExternalBillingKey($idempotencyKey);
        if ($amountMinor < 1 || $reason === '' || $idempotencyKey === '') {
            throw ValidationException::withMessages(['amount' => 'A credit reversal needs a positive amount, a reason and an idempotency key.']);
        }
        $pre = CreditLedgerEntry::withoutTenantScope()->findOrFail($entry->id);
        $this->assertRefundTenantContext((int) $pre->tenant_id);
        $this->freshBillingActor($actor, (int) $pre->tenant_id, (int) $pre->branch_id, 'billing.credits.manage');
        $payloadHash = $this->creditPayloadHash(['reverse', $pre->id, $amountMinor, $reason]);

        try {
            return DB::transaction(function () use ($actor, $pre, $amountMinor, $reason, $idempotencyKey, $payloadHash) {
                $this->lockBillingIdentityGate((int) $pre->tenant_id, $idempotencyKey);
                $this->assertBillingIdentityFree((int) $pre->tenant_id, $idempotencyKey, 'credit');
                $lockedInvoice = null;
                if ($pre->invoice_id !== null) {
                    $lockedInvoice = $this->lockInvoiceHierarchy((int) $pre->invoice_id);
                } else {
                    Branch::withoutTenantScope()->lockForUpdate()->findOrFail($pre->branch_id);
                }
                $lockedCustomer = Customer::withoutTenantScope()->lockForUpdate()->findOrFail($pre->customer_id);
                $locked = CreditLedgerEntry::withoutTenantScope()->lockForUpdate()->findOrFail($pre->id);
                if ((int) $lockedCustomer->tenant_id !== (int) $locked->tenant_id
                    || ($lockedInvoice !== null && (int) $lockedInvoice->tenant_id !== (int) $locked->tenant_id)) {
                    throw ValidationException::withMessages(['credit' => 'Credit entry does not belong to this restaurant.']);
                }
                $freshActor = $this->freshBillingActor($actor, (int) $locked->tenant_id, (int) $locked->branch_id, 'billing.credits.manage');

                $existing = $this->creditReplay((int) $locked->tenant_id, $idempotencyKey, $payloadHash);
                if ($existing) {
                    return $existing;
                }
                if (! in_array($locked->entry_type, ['credit_grant', 'credit_applied'], true)) {
                    throw ValidationException::withMessages(['credit' => 'Only a credit grant or application can be reversed.']);
                }
                $alreadyReversed = (string) CreditLedgerEntry::withoutTenantScope()
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('reversal_of_id', $locked->id)
                    ->sum('amount_minor');
                if (bccomp(bcadd($alreadyReversed, (string) $amountMinor), (string) $locked->amount_minor) > 0) {
                    throw ValidationException::withMessages(['amount' => 'Reversal exceeds the unreversed remainder of this credit entry.']);
                }
                if ($locked->entry_type === 'credit_grant'
                    && bccomp((string) $amountMinor, $this->derivedCreditBalance((int) $locked->tenant_id, (int) $lockedCustomer->id)) > 0) {
                    throw ValidationException::withMessages(['amount' => 'Grant reversal would take the customer credit balance below zero.']);
                }

                $reversal = CreditLedgerEntry::create([
                    'tenant_id' => $locked->tenant_id,
                    'branch_id' => $locked->branch_id,
                    'customer_id' => $lockedCustomer->id,
                    'entry_type' => 'credit_reversed',
                    'amount_minor' => $amountMinor,
                    'invoice_id' => $locked->invoice_id,
                    'reversal_of_id' => $locked->id,
                    'reason' => $reason,
                    'actor_membership_id' => $freshActor->id,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                ]);
                $lockedInvoice?->refreshPaymentCache();
                $this->outbox->record('credit.reversed', 'credit_ledger_entry', (string) $reversal->id, [
                    'customer_id' => $lockedCustomer->id, 'reversal_of_id' => $locked->id, 'amount_minor' => $amountMinor,
                ], (int) $locked->tenant_id);

                return $reversal;
            });
        } catch (QueryException $e) {
            $winner = $this->creditReplay((int) $pre->tenant_id, $idempotencyKey, $payloadHash);
            if (! $winner) {
                throw $e;
            }

            return $winner;
        }
    }

    /** Derived customer credit balance in paisa (never stored). */
    public function customerCreditBalance(TenantMembership $actor, Customer $customer): int
    {
        $this->assertRefundTenantContext((int) $customer->tenant_id);
        $fresh = TenantMembership::withoutTenantScope()->find($actor->id);
        if ($fresh === null
            || (int) $fresh->tenant_id !== (int) $customer->tenant_id
            || ! RolePermissions::allows($fresh, 'billing.credits.manage')) {
            throw new AuthorizationException('You cannot view customer credit for this restaurant.');
        }

        return (int) $this->derivedCreditBalance((int) $customer->tenant_id, (int) $customer->id);
    }

    /**
     * Aged outstanding list for one branch (plan 7): every
     * live invoice with a collectible balance, oldest first,
     * with age bucket and derived follow-up state
     * (open / reminded; settled and written-off invoices have
     * no balance and leave the list).
     *
     * @return list<array{invoice_id: int, invoice_no: int, customer_id: int|null, table_session_id: int|null, business_date: string, age_days: int, age_bucket: string, balance_minor: int, state: string}>
     */
    public function outstandingInvoices(TenantMembership $actor, Branch $branch): array
    {
        $this->assertRefundTenantContext((int) $branch->tenant_id);
        $this->freshBillingActor($actor, (int) $branch->tenant_id, (int) $branch->id, 'billing.view');

        $today = BusinessDate::forBranch($branch);
        $invoices = Invoice::withoutTenantScope()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('status', '!=', 'voided')
            ->where('balance_minor_cache', '>', 0)
            ->orderBy('business_date')
            ->orderBy('id')
            ->get();

        return $invoices->map(function (Invoice $invoice) use ($today) {
            $businessDate = Carbon::parse((string) $invoice->business_date);
            $ageDays = max(0, (int) $businessDate->diffInDays(Carbon::parse($today), false));
            $latest = OutstandingFollowup::withoutTenantScope()
                ->where('tenant_id', $invoice->tenant_id)
                ->where('invoice_id', $invoice->id)
                ->latest('id')
                ->first();

            return [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (int) $invoice->invoice_no,
                'customer_id' => $invoice->loyalty_customer_id !== null
                    ? (int) $invoice->loyalty_customer_id
                    : $invoice->customer()?->id,
                'table_session_id' => $invoice->table_session_id !== null ? (int) $invoice->table_session_id : null,
                'business_date' => $businessDate->toDateString(),
                'age_days' => $ageDays,
                'age_bucket' => match (true) {
                    $ageDays <= 7 => '0-7',
                    $ageDays <= 30 => '8-30',
                    $ageDays <= 60 => '31-60',
                    default => '61+',
                },
                'balance_minor' => (int) $invoice->balance_minor_cache,
                'state' => $latest?->entry_type === 'reminder' ? 'reminded' : 'open',
            ];
        })->values()->all();
    }

    /** Record a follow-up reminder on an outstanding invoice. */
    public function remindOutstanding(TenantMembership $actor, Invoice $invoice, string $note, string $idempotencyKey): OutstandingFollowup
    {
        return $this->recordFollowup($actor, $invoice, 'reminder', 0, $note, $idempotencyKey, 'billing.outstanding.manage');
    }

    /**
     * Write off part or all of an outstanding balance.
     * Owner-only (plan 7); the written-off part leaves the
     * collectible balance without minting a payment.
     */
    public function writeOffOutstanding(TenantMembership $actor, Invoice $invoice, int $amountMinor, string $reason, string $idempotencyKey): OutstandingFollowup
    {
        if ($amountMinor < 1) {
            throw ValidationException::withMessages(['amount' => 'A write-off needs a positive amount.']);
        }

        return $this->recordFollowup($actor, $invoice, 'writeoff', $amountMinor, $reason, $idempotencyKey, 'billing.writeoff');
    }

    /** Reverse part or all of a write-off (owner-only), reopening that part of the balance. */
    public function reverseOutstandingWriteOff(TenantMembership $actor, OutstandingFollowup $writeOff, int $amountMinor, string $reason, string $idempotencyKey): OutstandingFollowup
    {
        $reason = trim($reason);
        $idempotencyKey = trim($idempotencyKey);
        $this->assertExternalBillingKey($idempotencyKey);
        if ($amountMinor < 1 || $reason === '' || $idempotencyKey === '') {
            throw ValidationException::withMessages(['amount' => 'A write-off reversal needs a positive amount, a reason and an idempotency key.']);
        }
        $pre = OutstandingFollowup::withoutTenantScope()->findOrFail($writeOff->id);
        $this->assertRefundTenantContext((int) $pre->tenant_id);
        $this->freshBillingActor($actor, (int) $pre->tenant_id, (int) $pre->branch_id, 'billing.writeoff');
        $payloadHash = $this->creditPayloadHash(['writeoff_reversal', $pre->id, $amountMinor, $reason]);

        try {
            return DB::transaction(function () use ($actor, $pre, $amountMinor, $reason, $idempotencyKey, $payloadHash) {
                $this->lockBillingIdentityGate((int) $pre->tenant_id, $idempotencyKey);
                $this->assertBillingIdentityFree((int) $pre->tenant_id, $idempotencyKey, 'followup');
                $lockedInvoice = $this->lockInvoiceHierarchy((int) $pre->invoice_id);
                $locked = OutstandingFollowup::withoutTenantScope()->lockForUpdate()->findOrFail($pre->id);
                if ((int) $lockedInvoice->tenant_id !== (int) $locked->tenant_id
                    || (int) $lockedInvoice->branch_id !== (int) $locked->branch_id) {
                    throw ValidationException::withMessages(['invoice' => 'Write-off does not belong to this invoice.']);
                }
                $freshActor = $this->freshBillingActor($actor, (int) $locked->tenant_id, (int) $locked->branch_id, 'billing.writeoff');

                $existing = $this->followupReplay((int) $locked->tenant_id, $idempotencyKey, $payloadHash);
                if ($existing) {
                    return $existing;
                }
                if ($locked->entry_type !== 'writeoff' || $lockedInvoice->status === 'voided') {
                    throw ValidationException::withMessages(['writeoff' => 'Only a write-off on a live invoice can be reversed.']);
                }
                $alreadyReversed = (string) OutstandingFollowup::withoutTenantScope()
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('reversal_of_id', $locked->id)
                    ->sum('amount_minor');
                if (bccomp(bcadd($alreadyReversed, (string) $amountMinor), (string) $locked->amount_minor) > 0) {
                    throw ValidationException::withMessages(['amount' => 'Reversal exceeds the unreversed remainder of this write-off.']);
                }

                $reversal = OutstandingFollowup::create([
                    'tenant_id' => $locked->tenant_id,
                    'branch_id' => $locked->branch_id,
                    'invoice_id' => $lockedInvoice->id,
                    'entry_type' => 'writeoff_reversal',
                    'amount_minor' => $amountMinor,
                    'reversal_of_id' => $locked->id,
                    'note' => $reason,
                    'actor_membership_id' => $freshActor->id,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                ]);
                $lockedInvoice->refreshPaymentCache();
                $this->outbox->record('outstanding.writeoff_reversed', 'outstanding_followup', (string) $reversal->id, [
                    'invoice_id' => $lockedInvoice->id, 'amount_minor' => $amountMinor,
                ], (int) $locked->tenant_id);

                return $reversal;
            });
        } catch (QueryException $e) {
            $winner = $this->followupReplay((int) $pre->tenant_id, $idempotencyKey, $payloadHash);
            if (! $winner) {
                throw $e;
            }

            return $winner;
        }
    }

    private function recordFollowup(TenantMembership $actor, Invoice $invoice, string $entryType, int $amountMinor, string $note, string $idempotencyKey, string $ability): OutstandingFollowup
    {
        $note = trim($note);
        $idempotencyKey = trim($idempotencyKey);
        $this->assertExternalBillingKey($idempotencyKey);
        if ($note === '' || $idempotencyKey === '') {
            throw ValidationException::withMessages(['note' => 'A follow-up needs a note and an idempotency key.']);
        }
        $this->assertRefundTenantContext((int) $invoice->tenant_id);
        $this->freshBillingActor($actor, (int) $invoice->tenant_id, (int) $invoice->branch_id, $ability);
        $payloadHash = $this->creditPayloadHash([$entryType, $invoice->id, $amountMinor, $note]);

        try {
            return DB::transaction(function () use ($actor, $invoice, $entryType, $amountMinor, $note, $idempotencyKey, $ability, $payloadHash) {
                $this->lockBillingIdentityGate((int) $invoice->tenant_id, $idempotencyKey);
                $this->assertBillingIdentityFree((int) $invoice->tenant_id, $idempotencyKey, 'followup');
                $lockedInvoice = $this->lockInvoiceHierarchy($invoice->id);
                $freshActor = $this->freshBillingActor($actor, (int) $lockedInvoice->tenant_id, (int) $lockedInvoice->branch_id, $ability);

                $existing = $this->followupReplay((int) $lockedInvoice->tenant_id, $idempotencyKey, $payloadHash);
                if ($existing) {
                    return $existing;
                }
                if ($lockedInvoice->status === 'voided' || $lockedInvoice->balance_minor_cache < 1) {
                    throw ValidationException::withMessages(['invoice' => 'This invoice has no outstanding balance.']);
                }
                if ($entryType === 'writeoff' && $amountMinor > $lockedInvoice->balance_minor_cache) {
                    throw ValidationException::withMessages(['amount' => 'Write-off exceeds the outstanding balance.']);
                }

                $followup = OutstandingFollowup::create([
                    'tenant_id' => $lockedInvoice->tenant_id,
                    'branch_id' => $lockedInvoice->branch_id,
                    'invoice_id' => $lockedInvoice->id,
                    'entry_type' => $entryType,
                    'amount_minor' => $amountMinor,
                    'note' => $note,
                    'actor_membership_id' => $freshActor->id,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                ]);
                if ($entryType === 'writeoff') {
                    $lockedInvoice->refreshPaymentCache();
                    // Write-off completing settlement earns on
                    // collected cash only, like credit.
                    app(LoyaltyService::class)->earnForPaidInvoice($lockedInvoice->fresh());
                }
                $this->outbox->record(
                    $entryType === 'writeoff' ? 'outstanding.written_off' : 'outstanding.reminded',
                    'outstanding_followup',
                    (string) $followup->id,
                    ['invoice_id' => $lockedInvoice->id, 'amount_minor' => $amountMinor],
                    (int) $lockedInvoice->tenant_id,
                );

                return $followup;
            });
        } catch (QueryException $e) {
            $winner = $this->followupReplay((int) $invoice->tenant_id, $idempotencyKey, $payloadHash);
            if (! $winner) {
                throw $e;
            }

            return $winner;
        }
    }

    /**
     * Canonical invoice hierarchy: invoice -> its orders ID
     * order -> branch. Callers then lock customer / ledger
     * rows, matching recordPayment exactly.
     */
    private function lockInvoiceHierarchy(int $invoiceId): Invoice
    {
        $lockedInvoice = Invoice::withoutTenantScope()->lockForUpdate()->findOrFail($invoiceId);
        $this->lockInvoiceOrders(collect([$lockedInvoice]));
        Branch::withoutTenantScope()->lockForUpdate()->findOrFail($lockedInvoice->branch_id);

        return $lockedInvoice;
    }

    /** @param  Collection<int, Invoice>  $invoices */
    private function lockInvoiceOrders($invoices): void
    {
        $orderIds = $invoices
            ->flatMap(fn (Invoice $invoice) => collect([$invoice->order_id])
                ->merge($invoice->lines()->join('order_items', 'order_items.id', '=', 'invoice_lines.order_item_id')->pluck('order_items.order_id')))
            ->filter()->unique()->sort()->values();
        foreach ($orderIds as $orderId) {
            Order::withoutTenantScope()->lockForUpdate()->find($orderId);
        }
    }

    /** Signed derived balance as a bcmath string: grants − applications ∓ reversals. */
    private function derivedCreditBalance(int $tenantId, int $customerId): string
    {
        $sum = fn (string $type) => (string) CreditLedgerEntry::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->where('entry_type', $type)
            ->sum('amount_minor');
        $reversalSum = fn (string $ofType) => (string) CreditLedgerEntry::withoutTenantScope()
            ->join('credit_ledger_entries as original', 'original.id', '=', 'credit_ledger_entries.reversal_of_id')
            ->where('credit_ledger_entries.tenant_id', $tenantId)
            ->where('credit_ledger_entries.customer_id', $customerId)
            ->where('credit_ledger_entries.entry_type', 'credit_reversed')
            ->where('original.entry_type', $ofType)
            ->sum('credit_ledger_entries.amount_minor');

        return bcsub(
            bcadd(bcsub($sum('credit_grant'), $sum('credit_applied')), $reversalSum('credit_applied')),
            $reversalSum('credit_grant'),
        );
    }

    private function netCreditGrantsForPayment(int $tenantId, int $paymentId): string
    {
        $granted = (string) CreditLedgerEntry::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('entry_type', 'credit_grant')
            ->where('source_payment_id', $paymentId)
            ->sum('amount_minor');
        $reversed = (string) CreditLedgerEntry::withoutTenantScope()
            ->join('credit_ledger_entries as original', 'original.id', '=', 'credit_ledger_entries.reversal_of_id')
            ->where('credit_ledger_entries.tenant_id', $tenantId)
            ->where('credit_ledger_entries.entry_type', 'credit_reversed')
            ->where('original.source_payment_id', $paymentId)
            ->sum('credit_ledger_entries.amount_minor');

        return bcsub($granted, $reversed);
    }

    private function creditReplay(int $tenantId, string $idempotencyKey, string $payloadHash): ?CreditLedgerEntry
    {
        $existing = CreditLedgerEntry::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing && ! hash_equals((string) $existing->payload_hash, $payloadHash)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This idempotency key was already used for a different credit operation.',
            ]);
        }

        return $existing;
    }

    private function followupReplay(int $tenantId, string $idempotencyKey, string $payloadHash): ?OutstandingFollowup
    {
        $existing = OutstandingFollowup::withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing && ! hash_equals((string) $existing->payload_hash, $payloadHash)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This idempotency key was already used for a different follow-up.',
            ]);
        }

        return $existing;
    }

    /** @param list<mixed> $parts */
    private function creditPayloadHash(array $parts): string
    {
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    /**
     * Reload the acting membership and check tenant, branch pin
     * and ability on the fresh row, before any replay lookup.
     */
    private function freshBillingActor(TenantMembership $actor, int $tenantId, int $branchId, string $ability): TenantMembership
    {
        $fresh = TenantMembership::withoutTenantScope()->find($actor->id);
        if ($fresh === null
            || (int) $fresh->tenant_id !== $tenantId
            || ($fresh->branch_id !== null && (int) $fresh->branch_id !== $branchId)
            || ! RolePermissions::allows($fresh, $ability)) {
            throw new AuthorizationException('You cannot perform this billing action for this branch.');
        }

        return $fresh;
    }
}
