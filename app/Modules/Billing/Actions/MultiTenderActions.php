<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Models\CreditLedgerEntry;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\MultiTenderSettlement;
use App\Modules\Billing\Models\Payment;
use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * P3-04c multi-payment polish (plan 7): one invoice settled by
 * several tenders (cash + bkash + credit) in ONE transaction,
 * with per-tender change rules. Used by BillingActions.
 *
 * Settlement identity (Nila P1): the settlement is a durable
 * append-only row binding the tenant idempotency key to a
 * canonical payload hash and the exact payment/credit rows it
 * created. Tenders are canonicalised (method aliases/case,
 * reference whitespace, exact non-cash tendered, tender order)
 * before hashing, so equivalent aliases replay the original
 * while a subset/superset or any different payload conflicts.
 * Derived tender keys live in the reserved internal namespace
 * external payment/credit callers cannot squat, and a derived
 * row without a settlement identity is never adopted.
 *
 * QR disposition: QR is a payment channel, not a tender
 * method. A QR collection is recorded as its underlying
 * bkash/nagad/card/bank payment with the transaction
 * reference; method 'qr' is rejected, never silently mapped
 * (the same QR can settle through different providers).
 *
 * Per-tender rules:
 * - cash: tendered may exceed the applied amount; the excess is
 *   that tender's change (tendered below amount is refused).
 *   Cash carries no transaction reference.
 * - bkash/nagad/card/bank: exact only — tendered, when given,
 *   must equal the amount (no change on non-cash), and a
 *   reference (transaction id) is required.
 * - credit: applies the invoice customer's derived credit
 *   balance (billing.credits.manage, owner/manager) as an
 *   allocation-like ledger entry, never a minted payment.
 *
 * Applied/change totals are checked signed-64 arithmetic:
 * overflow rejects before any lock or row, never wraps to
 * float. The applied sum may be partial but never exceeds the
 * collectible balance. Any tender failing rolls back every
 * earlier tender — settlement is all-or-nothing.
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
     * @return array{settlement_id: int, payments: list<Payment>, credit_entries: list<CreditLedgerEntry>, applied_minor: int, change_minor: int, balance_minor: int}
     */
    public function settleInvoiceMultiTender(TenantMembership $actor, Invoice $invoice, array $tenders, string $idempotencyKey): array
    {
        $idempotencyKey = trim($idempotencyKey);
        $this->assertExternalBillingKey($idempotencyKey);
        if (strlen($idempotencyKey) > 255) {
            throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key is too long.']);
        }
        [$tenders, $applied, $change] = $this->normalizeTenders($tenders);

        $pre = Invoice::withoutTenantScope()->findOrFail($invoice->id);
        $this->assertRefundTenantContext((int) $pre->tenant_id);
        $this->freshBillingActor($actor, (int) $pre->tenant_id, (int) $pre->branch_id, 'billing.charge');
        if (collect($tenders)->contains(fn (array $t) => $t['method'] === 'credit')) {
            $this->freshBillingActor($actor, (int) $pre->tenant_id, (int) $pre->branch_id, 'billing.credits.manage');
        }
        $payloadHash = $this->multiTenderPayloadHash($pre, $tenders);

        // No pre-gate replay shortcut (Nila residual): even a
        // committed winner is read back only under the identity
        // gate, after the fresh-actor recheck, so a retry queued
        // behind a same-key rival cannot return the settlement
        // to an actor suspended while it waited.
        try {
            return DB::transaction(function () use ($actor, $pre, $tenders, $idempotencyKey, $payloadHash, $applied, $change) {
                // Identity gate before the cash-session and
                // invoice locks: a same-key winner still in
                // flight — including a non-cash settlement
                // that never touches this drawer, so a register
                // close can commit ahead of it — is waited out,
                // then replayed/conflicted from the committed
                // identity. The error-path reread alone cannot
                // see an uncommitted winner.
                $this->lockBillingIdentityGate((int) $pre->tenant_id, $idempotencyKey);
                $this->freshBillingActor($actor, (int) $pre->tenant_id, (int) $pre->branch_id, 'billing.charge');
                if (collect($tenders)->contains(fn (array $t) => $t['method'] === 'credit')) {
                    $this->freshBillingActor($actor, (int) $pre->tenant_id, (int) $pre->branch_id, 'billing.credits.manage');
                }
                $winner = $this->multiTenderReplay($pre, $tenders, $idempotencyKey, $payloadHash);
                if ($winner !== null) {
                    return $winner;
                }

                $branch = Branch::withoutTenantScope()->findOrFail($pre->branch_id);
                if (collect($tenders)->contains(fn (array $t) => $t['method'] === 'cash')) {
                    $this->openCashSessionFor($branch);
                }
                $locked = $this->lockInvoiceHierarchy((int) $pre->id);
                $freshActor = $this->freshBillingActor($actor, (int) $locked->tenant_id, (int) $locked->branch_id, 'billing.charge');
                if (collect($tenders)->contains(fn (array $t) => $t['method'] === 'credit')) {
                    $this->freshBillingActor($actor, (int) $locked->tenant_id, (int) $locked->branch_id, 'billing.credits.manage');
                }

                if ($locked->status === 'voided' || $locked->balance_minor_cache < 1) {
                    throw ValidationException::withMessages(['invoice' => 'This invoice has no collectible balance.']);
                }
                if ($applied > $locked->balance_minor_cache) {
                    throw ValidationException::withMessages(['tenders' => 'Tenders exceed the invoice balance.']);
                }

                $payments = [];
                $creditEntries = [];
                foreach ($tenders as $i => $tender) {
                    $tenderKey = $this->multiTenderDerivedKey((int) $locked->tenant_id, $idempotencyKey, $i);
                    if ($tender['method'] === 'credit') {
                        $customerId = $locked->loyalty_customer_id ?? $locked->customer()?->id;
                        if ($customerId === null) {
                            throw ValidationException::withMessages(['tenders' => 'Credit can only settle an invoice belonging to a customer.']);
                        }
                        $customer = Customer::withoutTenantScope()->findOrFail($customerId);
                        $creditEntries[] = $this->applyCustomerCreditInternal($actor, $customer, $locked, $tender['amount_minor'], $tenderKey);
                    } else {
                        $payments[] = $this->recordPaymentInternal(
                            $branch,
                            $tender['method'],
                            $tender['amount_minor'],
                            [$locked->id => $tender['amount_minor']],
                            $tenderKey,
                            $freshActor,
                            $tender['tendered_minor'],
                            $tender['reference'],
                        );
                    }
                }

                $balance = (int) $locked->fresh()->balance_minor_cache;
                $settlement = MultiTenderSettlement::create([
                    'tenant_id' => $locked->tenant_id,
                    'branch_id' => $locked->branch_id,
                    'invoice_id' => $locked->id,
                    'actor_membership_id' => $freshActor->id,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'applied_minor' => $applied,
                    'change_minor' => $change,
                    'balance_after_minor' => $balance,
                    'payment_ids' => collect($payments)->pluck('id')->map(fn ($id) => (int) $id)->all(),
                    'credit_entry_ids' => collect($creditEntries)->pluck('id')->map(fn ($id) => (int) $id)->all(),
                ]);
                $this->outbox->record('invoice.multi_tender_settled', 'invoice', (string) $locked->id, [
                    'settlement_id' => $settlement->id,
                    'applied_minor' => $applied,
                    'change_minor' => $change,
                    'balance_minor' => $balance,
                    'methods' => array_column($tenders, 'method'),
                ], (int) $locked->tenant_id);

                return [
                    'settlement_id' => (int) $settlement->id,
                    'payments' => $payments,
                    'credit_entries' => $creditEntries,
                    'applied_minor' => $applied,
                    'change_minor' => $change,
                    'balance_minor' => $balance,
                ];
            });
        } catch (ValidationException $e) {
            // Concurrent replay timing (Nila residual): a
            // same-key retry queued on the cash-session row
            // behind the winner AND a register close reaches
            // the session check only after the winner committed
            // and the session closed. The settlement identity
            // exists by then, so replay/conflict from it
            // instead of failing "no open session" — a retry
            // must never lose the original result to drawer
            // timing. No identity means the cash error stands.
            if (! array_key_exists('cash', $e->errors())) {
                throw $e;
            }
            $winner = $this->multiTenderReplay($pre, $tenders, $idempotencyKey, $payloadHash);
            if ($winner === null) {
                throw $e;
            }

            return $winner;
        } catch (QueryException $e) {
            $winner = $this->multiTenderReplay($pre, $tenders, $idempotencyKey, $payloadHash);
            if ($winner === null) {
                throw $e;
            }

            return $winner;
        }
    }

    /**
     * @param  array<int, mixed>  $tenders
     * @return array{list<array{method: string, amount_minor: int, tendered_minor: int|null, reference: string|null}>, int, int}
     */
    private function normalizeTenders(array $tenders): array
    {
        if ($tenders === [] || count($tenders) > 10) {
            throw ValidationException::withMessages(['tenders' => 'A multi-tender settlement needs between 1 and 10 tenders.']);
        }
        $normalized = [];
        $references = [];
        $applied = '0';
        $change = '0';
        foreach (array_values($tenders) as $tender) {
            if (! is_array($tender)) {
                throw ValidationException::withMessages(['tenders' => 'Each tender needs a method and an amount.']);
            }
            $method = $this->canonicalPaymentMethod((string) ($tender['method'] ?? ''));
            $amount = $tender['amount_minor'] ?? null;
            $tendered = $tender['tendered_minor'] ?? null;
            $reference = isset($tender['reference']) ? trim((string) $tender['reference']) : null;
            $reference = $reference === '' ? null : $reference;
            if (! is_int($amount) || $amount < 1 || ($reference !== null && strlen($reference) > 255)) {
                throw ValidationException::withMessages(['tenders' => 'Each tender needs a known method and a positive amount.']);
            }
            if ($method === 'cash') {
                if ($reference !== null) {
                    throw ValidationException::withMessages(['tenders' => 'Cash tenders carry no transaction reference.']);
                }
                if ($tendered !== null && (! is_int($tendered) || $tendered < $amount)) {
                    throw ValidationException::withMessages(['tenders' => 'Cash tendered is less than the cash amount.']);
                }
                $change = bcadd($change, (string) (($tendered ?? $amount) - $amount));
            } elseif ($method === 'credit') {
                if ($tendered !== null || $reference !== null) {
                    throw ValidationException::withMessages(['tenders' => 'Credit tenders have no tendered amount, change or reference.']);
                }
            } else {
                if ($tendered !== null && $tendered !== $amount) {
                    throw ValidationException::withMessages(['tenders' => 'Non-cash tenders are exact; change is cash-only.']);
                }
                if ($reference === null) {
                    throw ValidationException::withMessages(['tenders' => 'Non-cash tenders need a transaction reference.']);
                }
                if (in_array($method.':'.$reference, $references, true)) {
                    throw ValidationException::withMessages(['tenders' => 'Duplicate tender reference in one settlement.']);
                }
                $references[] = $method.':'.$reference;
            }
            $applied = bcadd($applied, (string) $amount);
            $normalized[] = [
                'method' => $method,
                'amount_minor' => $amount,
                'tendered_minor' => $method === 'cash' ? ($tendered ?? $amount) : null,
                'reference' => $method === 'cash' || $method === 'credit' ? null : $reference,
            ];
        }
        if (bccomp($applied, (string) PHP_INT_MAX) > 0 || bccomp($change, (string) PHP_INT_MAX) > 0) {
            throw ValidationException::withMessages(['tenders' => 'Settlement totals exceed the supported money range.']);
        }
        usort($normalized, fn (array $a, array $b) => strcmp(
            json_encode($a, JSON_THROW_ON_ERROR),
            json_encode($b, JSON_THROW_ON_ERROR),
        ));

        return [$normalized, (int) $applied, (int) $change];
    }

    /** @param list<array{method: string, amount_minor: int, tendered_minor: int|null, reference: string|null}> $tenders */
    private function multiTenderPayloadHash(Invoice $invoice, array $tenders): string
    {
        return hash('sha256', json_encode([
            'multi_tender_settlement',
            (int) $invoice->tenant_id,
            (int) $invoice->branch_id,
            (int) $invoice->id,
            $invoice->loyalty_customer_id !== null ? (int) $invoice->loyalty_customer_id : $invoice->customer()?->id,
            $tenders,
        ], JSON_THROW_ON_ERROR));
    }

    private function multiTenderDerivedKey(int $tenantId, string $idempotencyKey, int $index): string
    {
        return 'internal:multi-tender:'.hash('sha256', $tenantId.':'.$idempotencyKey).':tender:'.$index;
    }

    /**
     * @param  list<array{method: string, amount_minor: int, tendered_minor: int|null, reference: string|null}>  $tenders
     * @return array{settlement_id: int, payments: list<Payment>, credit_entries: list<CreditLedgerEntry>, applied_minor: int, change_minor: int, balance_minor: int}|null
     */
    private function multiTenderReplay(Invoice $invoice, array $tenders, string $idempotencyKey, string $payloadHash): ?array
    {
        $settlement = MultiTenderSettlement::withoutTenantScope()
            ->where('tenant_id', $invoice->tenant_id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($settlement === null) {
            // The exact key itself may not be squatted by a
            // sibling billing operation either.
            $this->assertBillingIdentityFree((int) $invoice->tenant_id, $idempotencyKey, 'settlement');
            foreach ($tenders as $i => $tender) {
                $derivedKey = $this->multiTenderDerivedKey((int) $invoice->tenant_id, $idempotencyKey, $i);
                $squatted = Payment::withoutTenantScope()
                    ->where('tenant_id', $invoice->tenant_id)
                    ->where('idempotency_key', $derivedKey)
                    ->exists()
                    || CreditLedgerEntry::withoutTenantScope()
                        ->where('tenant_id', $invoice->tenant_id)
                        ->where('idempotency_key', $derivedKey)
                        ->exists();
                if ($squatted) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different settlement.']);
                }
            }

            return null;
        }
        if (! hash_equals((string) $settlement->payload_hash, $payloadHash)
            || (int) $settlement->branch_id !== (int) $invoice->branch_id
            || (int) $settlement->invoice_id !== (int) $invoice->id) {
            throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different settlement.']);
        }

        $payments = collect($settlement->payment_ids ?? [])
            ->map(fn ($id) => Payment::withoutTenantScope()
                ->where('tenant_id', $invoice->tenant_id)
                ->where('branch_id', $invoice->branch_id)
                ->findOrFail((int) $id))
            ->all();
        $creditEntries = collect($settlement->credit_entry_ids ?? [])
            ->map(fn ($id) => CreditLedgerEntry::withoutTenantScope()
                ->where('tenant_id', $invoice->tenant_id)
                ->where('branch_id', $invoice->branch_id)
                ->where('invoice_id', $invoice->id)
                ->findOrFail((int) $id))
            ->all();
        $expectedPayments = collect($tenders)->where('method', '!=', 'credit')->count();
        $expectedCredit = collect($tenders)->where('method', 'credit')->count();
        if (count($payments) !== $expectedPayments || count($creditEntries) !== $expectedCredit) {
            throw ValidationException::withMessages(['idempotency_key' => 'This settlement identity does not match its tender rows.']);
        }

        return [
            'settlement_id' => (int) $settlement->id,
            'payments' => $payments,
            'credit_entries' => $creditEntries,
            'applied_minor' => (int) $settlement->applied_minor,
            'change_minor' => (int) $settlement->change_minor,
            'balance_minor' => (int) $settlement->balance_after_minor,
        ];
    }
}
