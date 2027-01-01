<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Models\CreditLedgerEntry;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Payment;
use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * P3-04c multi-payment polish (plan 7): one invoice settled by
 * several tenders (cash + bkash + credit) in ONE transaction,
 * with per-tender change rules. Used by BillingActions.
 *
 * Per-tender rules:
 * - cash: tendered may exceed the applied amount; the excess is
 *   that tender's change (tendered below amount is refused).
 * - bkash/nagad/card/bank: exact only — tendered, when given,
 *   must equal the amount (no change on non-cash), and a
 *   reference (transaction id) is required.
 * - credit: applies the invoice customer's derived credit
 *   balance (billing.credits.manage, owner/manager) as an
 *   allocation-like ledger entry, never a minted payment.
 *
 * The applied sum may be partial but never exceeds the
 * collectible balance. Any tender failing rolls back every
 * earlier tender — settlement is all-or-nothing. Idempotency:
 * each tender derives its own key from the settlement key;
 * same key + same payload replays the original rows, same key
 * + different payload conflicts and changes nothing.
 *
 * Lock order matches recordPayment / credit application:
 * cash session (when a cash tender is present) -> invoice ->
 * orders -> branch -> customer, so multi-tender settlement
 * serialises against sibling payments instead of deadlocking.
 */
trait MultiTenderActions
{
    /**
     * @param  list<array{method: string, amount_minor: int, tendered_minor?: int|null, reference?: string|null}>  $tenders
     * @return array{payments: list<Payment>, credit_entries: list<CreditLedgerEntry>, applied_minor: int, change_minor: int, balance_minor: int}
     */
    public function settleInvoiceMultiTender(TenantMembership $actor, Invoice $invoice, array $tenders, string $idempotencyKey): array
    {
        $idempotencyKey = trim($idempotencyKey);
        $tenders = $this->normalizeTenders($tenders);
        if ($idempotencyKey === '') {
            throw ValidationException::withMessages(['idempotency_key' => 'A multi-tender settlement needs an idempotency key.']);
        }

        $pre = Invoice::withoutTenantScope()->findOrFail($invoice->id);
        $this->assertRefundTenantContext((int) $pre->tenant_id);
        // Authorisation before any replay lookup: an unauthorised
        // actor cannot use another actor's key to read back a
        // settlement. A credit tender additionally needs
        // billing.credits.manage (owner/manager).
        $this->freshBillingActor($actor, (int) $pre->tenant_id, (int) $pre->branch_id, 'billing.charge');
        if (collect($tenders)->contains(fn (array $t) => $t['method'] === 'credit')) {
            $this->freshBillingActor($actor, (int) $pre->tenant_id, (int) $pre->branch_id, 'billing.credits.manage');
        }

        $existing = $this->multiTenderReplay($pre, $tenders, $idempotencyKey);
        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($actor, $pre, $tenders, $idempotencyKey) {
            $branch = Branch::withoutTenantScope()->findOrFail($pre->branch_id);
            // Cash session FIRST when cash is tendered, exactly
            // like recordPayment, before any invoice lock.
            if (collect($tenders)->contains(fn (array $t) => $t['method'] === 'cash')) {
                $this->openCashSessionFor($branch);
            }
            $locked = $this->lockInvoiceHierarchy((int) $pre->id);
            $freshActor = $this->freshBillingActor($actor, (int) $locked->tenant_id, (int) $locked->branch_id, 'billing.charge');
            if (collect($tenders)->contains(fn (array $t) => $t['method'] === 'credit')) {
                $this->freshBillingActor($actor, (int) $locked->tenant_id, (int) $locked->branch_id, 'billing.credits.manage');
            }

            // Replay recheck under the locks: a concurrent
            // same-key retry blocked here until the winner
            // committed and must return the winner's rows.
            $winner = $this->multiTenderReplay($locked, $tenders, $idempotencyKey);
            if ($winner !== null) {
                return $winner;
            }

            $applied = (int) array_sum(array_column($tenders, 'amount_minor'));
            if ($locked->status === 'voided' || $locked->balance_minor_cache < 1) {
                throw ValidationException::withMessages(['invoice' => 'This invoice has no collectible balance.']);
            }
            if ($applied > $locked->balance_minor_cache) {
                throw ValidationException::withMessages(['tenders' => 'Tenders exceed the invoice balance.']);
            }

            $payments = [];
            $creditEntries = [];
            $change = 0;
            foreach ($tenders as $i => $tender) {
                $tenderKey = $idempotencyKey.':tender:'.$i;
                if ($tender['method'] === 'credit') {
                    $customerId = $locked->loyalty_customer_id ?? $locked->customer()?->id;
                    if ($customerId === null) {
                        throw ValidationException::withMessages(['tenders' => 'Credit can only settle an invoice belonging to a customer.']);
                    }
                    $customer = Customer::withoutTenantScope()->findOrFail($customerId);
                    $creditEntries[] = $this->applyCustomerCredit($actor, $customer, $locked, $tender['amount_minor'], $tenderKey);
                } else {
                    $payments[] = $this->recordPayment(
                        $branch,
                        $tender['method'],
                        $tender['amount_minor'],
                        [$locked->id => $tender['amount_minor']],
                        $tenderKey,
                        $freshActor,
                        $tender['tendered_minor'],
                        $tender['reference'],
                    );
                    if ($tender['method'] === 'cash') {
                        $change += ($tender['tendered_minor'] ?? $tender['amount_minor']) - $tender['amount_minor'];
                    }
                }
            }

            $balance = (int) $locked->fresh()->balance_minor_cache;
            $this->outbox->record('invoice.multi_tender_settled', 'invoice', (string) $locked->id, [
                'applied_minor' => $applied,
                'change_minor' => $change,
                'balance_minor' => $balance,
                'methods' => array_column($tenders, 'method'),
            ], (int) $locked->tenant_id);

            return [
                'payments' => $payments,
                'credit_entries' => $creditEntries,
                'applied_minor' => $applied,
                'change_minor' => $change,
                'balance_minor' => $balance,
            ];
        });
    }

    /**
     * Validate and normalise tender shapes before any lock or
     * replay lookup, so a malformed payload can never replay or
     * partially settle.
     *
     * @param  array<int, mixed>  $tenders
     * @return list<array{method: string, amount_minor: int, tendered_minor: int|null, reference: string|null}>
     */
    private function normalizeTenders(array $tenders): array
    {
        if ($tenders === [] || count($tenders) > 10) {
            throw ValidationException::withMessages(['tenders' => 'A multi-tender settlement needs between 1 and 10 tenders.']);
        }
        $normalized = [];
        $references = [];
        foreach (array_values($tenders) as $tender) {
            if (! is_array($tender)) {
                throw ValidationException::withMessages(['tenders' => 'Each tender needs a method and an amount.']);
            }
            $method = (string) ($tender['method'] ?? '');
            $amount = $tender['amount_minor'] ?? null;
            $tendered = $tender['tendered_minor'] ?? null;
            $reference = isset($tender['reference']) ? trim((string) $tender['reference']) : null;
            if (! in_array($method, [...Payment::METHODS, 'credit'], true) || ! is_int($amount) || $amount < 1) {
                throw ValidationException::withMessages(['tenders' => 'Each tender needs a known method and a positive amount.']);
            }
            if ($method === 'cash') {
                if ($tendered !== null && (! is_int($tendered) || $tendered < $amount)) {
                    throw ValidationException::withMessages(['tenders' => 'Cash tendered is less than the cash amount.']);
                }
            } elseif ($method === 'credit') {
                if ($tendered !== null) {
                    throw ValidationException::withMessages(['tenders' => 'Credit tenders have no tendered amount or change.']);
                }
            } else {
                // Non-cash is exact: no change is ever given.
                if ($tendered !== null && $tendered !== $amount) {
                    throw ValidationException::withMessages(['tenders' => 'Non-cash tenders are exact; change is cash-only.']);
                }
                if ($reference === null || $reference === '') {
                    throw ValidationException::withMessages(['tenders' => 'Non-cash tenders need a transaction reference.']);
                }
                if (in_array($method.':'.$reference, $references, true)) {
                    throw ValidationException::withMessages(['tenders' => 'Duplicate tender reference in one settlement.']);
                }
                $references[] = $method.':'.$reference;
            }
            $normalized[] = [
                'method' => $method,
                'amount_minor' => $amount,
                'tendered_minor' => $method === 'cash' ? ($tendered ?? $amount) : null,
                'reference' => $reference === '' ? null : $reference,
            ];
        }

        return $normalized;
    }

    /**
     * Return the original settlement when every derived tender
     * key exists with an identical payload; conflict when any
     * derived key exists with a different payload (or only some
     * exist, which the atomic settlement can never produce).
     *
     * @param  list<array{method: string, amount_minor: int, tendered_minor: int|null, reference: string|null}>  $tenders
     * @return array{payments: list<Payment>, credit_entries: list<CreditLedgerEntry>, applied_minor: int, change_minor: int, balance_minor: int}|null
     */
    private function multiTenderReplay(Invoice $invoice, array $tenders, string $idempotencyKey): ?array
    {
        $payments = [];
        $creditEntries = [];
        $found = 0;
        foreach ($tenders as $i => $tender) {
            $tenderKey = $idempotencyKey.':tender:'.$i;
            if ($tender['method'] === 'credit') {
                $entry = CreditLedgerEntry::withoutTenantScope()
                    ->where('tenant_id', $invoice->tenant_id)
                    ->where('idempotency_key', $tenderKey)
                    ->first();
                if ($entry !== null) {
                    $found++;
                    if ($entry->entry_type !== 'credit_applied'
                        || (int) $entry->invoice_id !== (int) $invoice->id
                        || (int) $entry->amount_minor !== $tender['amount_minor']) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different settlement.']);
                    }
                    $creditEntries[] = $entry;
                }
            } else {
                $payment = Payment::withoutTenantScope()
                    ->where('tenant_id', $invoice->tenant_id)
                    ->where('idempotency_key', $tenderKey)
                    ->first();
                if ($payment !== null) {
                    $found++;
                    $allocated = (int) $payment->allocations()
                        ->where('invoice_id', $invoice->id)
                        ->sum('amount_minor');
                    if ($payment->method !== $tender['method']
                        || (int) $payment->amount_minor !== $tender['amount_minor']
                        || (int) $payment->branch_id !== (int) $invoice->branch_id
                        || $allocated !== $tender['amount_minor']
                        || ($tender['method'] === 'cash'
                            && (int) $payment->tendered_minor !== $tender['tendered_minor'])
                        || ($tender['method'] !== 'cash'
                            && (string) $payment->reference !== (string) $tender['reference'])) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different settlement.']);
                    }
                    $payments[] = $payment;
                }
            }
        }
        if ($found === 0) {
            return null;
        }
        if ($found !== count($tenders)) {
            throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different settlement.']);
        }

        $change = 0;
        foreach ($tenders as $tender) {
            if ($tender['method'] === 'cash') {
                $change += ($tender['tendered_minor'] ?? $tender['amount_minor']) - $tender['amount_minor'];
            }
        }

        return [
            'payments' => $payments,
            'credit_entries' => $creditEntries,
            'applied_minor' => (int) array_sum(array_column($tenders, 'amount_minor')),
            'change_minor' => $change,
            'balance_minor' => (int) $invoice->fresh()->balance_minor_cache,
        ];
    }
}
