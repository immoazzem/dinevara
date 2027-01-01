<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Models\CashMovement;
use App\Modules\Billing\Models\CashRegister;
use App\Modules\Billing\Models\CashRegisterSession;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Payment;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Support\BusinessDate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cash register sessions and the Z-report (spec 8.5).
 * Every operation enforces its spec section 10 permission
 * and branch ownership server-side: cashiers open and count,
 * managers/owners record movements and finalize close-out,
 * and the Z-report is a restricted financial report. Denied
 * operations throw before any record changes.
 */
class CashActions
{
    private function authorize(?TenantMembership $actor, string $ability, int $branchId): void
    {
        if (! RolePermissions::allows($actor, $ability)) {
            throw new AuthorizationException('You do not have permission for this cash operation.');
        }
        if ($actor->branch_id !== null && (int) $actor->branch_id !== $branchId) {
            throw new AuthorizationException('That cash register belongs to another branch.');
        }
    }

    public function openRegister(CashRegister $register, int $openingFloatMinor, ?TenantMembership $actor): CashRegisterSession
    {
        $this->authorize($actor, 'cash.open', (int) $register->branch_id);
        if ($openingFloatMinor < 0) {
            throw ValidationException::withMessages(['opening_float' => 'Opening float cannot be negative.']);
        }

        return DB::transaction(function () use ($register, $openingFloatMinor, $actor) {
            $locked = CashRegister::query()->lockForUpdate()->findOrFail($register->id);

            if ($locked->openSession()) {
                throw ValidationException::withMessages(['register' => 'This register already has an open session.']);
            }

            return CashRegisterSession::create([
                'tenant_id' => $locked->tenant_id,
                'branch_id' => $locked->branch_id,
                'cash_register_id' => $locked->id,
                'business_date' => BusinessDate::forBranch($locked->branch()->firstOrFail()),
                'opened_by' => $actor?->id,
                'opened_at' => now(),
                'opening_float_minor' => $openingFloatMinor,
                'status' => 'open',
            ]);
        });
    }

    /** Non-sale cash only (float top-ups, petty cash, bank drops). */
    public function recordMovement(CashRegisterSession $session, string $type, int $amountMinor, string $reason, ?TenantMembership $actor): CashMovement
    {
        $this->authorize($actor, 'cash.movements', (int) $session->branch_id);
        if (! in_array($type, ['in', 'out', 'drop', 'payout'], true)) {
            throw ValidationException::withMessages(['type' => 'Unknown cash movement type.']);
        }
        if ($amountMinor < 1) {
            throw ValidationException::withMessages(['amount' => 'Cash movement needs a positive amount.']);
        }

        return DB::transaction(function () use ($session, $type, $amountMinor, $reason, $actor) {
            $locked = CashRegisterSession::query()->lockForUpdate()->findOrFail($session->id);
            if ($locked->status !== 'open') {
                throw ValidationException::withMessages(['session' => 'Cash session is closed.']);
            }

            return $locked->movements()->create([
                'tenant_id' => $locked->tenant_id,
                'type' => $type,
                'amount_minor' => $amountMinor,
                'reason' => $reason,
                'actor' => $actor ? 'membership:'.$actor->id : null,
                'created_at' => now(),
            ]);
        });
    }

    /**
     * Record the close-out count (spec section 10: cashiers
     * open/count). The session stays open until a manager or
     * owner finalizes the close with closeRegister().
     */
    public function recordCount(CashRegisterSession $session, int $countedCashMinor, ?TenantMembership $actor): CashRegisterSession
    {
        $this->authorize($actor, 'cash.count', (int) $session->branch_id);
        if ($countedCashMinor < 0) {
            throw ValidationException::withMessages(['counted_cash' => 'Counted cash cannot be negative.']);
        }

        return DB::transaction(function () use ($session, $countedCashMinor, $actor) {
            $locked = CashRegisterSession::query()->lockForUpdate()->findOrFail($session->id);
            if ($locked->status !== 'open') {
                throw ValidationException::withMessages(['session' => 'Cash session is already closed.']);
            }

            $locked->forceFill([
                'counted_cash_minor' => $countedCashMinor,
                'counted_by' => $actor?->id,
                'counted_at' => now(),
                'version' => $locked->version + 1,
            ])->save();

            return $locked;
        });
    }

    public function closeRegister(CashRegisterSession $session, int $countedCashMinor, ?TenantMembership $actor): CashRegisterSession
    {
        $this->authorize($actor, 'cash.close', (int) $session->branch_id);
        if ($countedCashMinor < 0) {
            throw ValidationException::withMessages(['counted_cash' => 'Counted cash cannot be negative.']);
        }

        return DB::transaction(function () use ($session, $countedCashMinor, $actor) {
            $locked = CashRegisterSession::query()->lockForUpdate()->findOrFail($session->id);
            if ($locked->status !== 'open') {
                throw ValidationException::withMessages(['session' => 'Cash session is already closed.']);
            }

            $expected = $locked->expectedCashMinor();
            $variance = bcsub((string) $countedCashMinor, (string) $expected);
            if (bccomp($variance, (string) PHP_INT_MAX) > 0 || bccomp($variance, (string) PHP_INT_MIN) < 0) {
                throw ValidationException::withMessages(['cash' => 'Drawer variance exceeds the supported money range.']);
            }
            $locked->forceFill([
                'status' => 'closed',
                'closed_by' => $actor?->id,
                'closed_at' => now(),
                'expected_cash_minor' => $expected,
                'counted_cash_minor' => $countedCashMinor,
                'variance_minor' => (int) $variance,
                'version' => $locked->version + 1,
            ])->save();

            return $locked;
        });
    }

    /**
     * Z-report for a branch business date: generated from records,
     * reprintable, never editable (spec 8.5).
     */
    public function zReport(int $branchId, string $businessDate, ?TenantMembership $actor): array
    {
        $this->authorize($actor, 'cash.zreport', $branchId);
        $invoices = Invoice::query()
            ->where('branch_id', $branchId)
            ->whereDate('business_date', $businessDate)
            ->get();
        $payments = Payment::query()
            ->where('branch_id', $branchId)
            ->whereDate('business_date', $businessDate)
            ->where('status', 'captured')
            ->get();

        $byMethod = $payments->groupBy('method')->map(fn ($group) => [
            'count' => $group->count(),
            'amount_minor' => (int) $group->sum('amount_minor'),
        ])->all();

        $sessions = CashRegisterSession::query()
            ->where('branch_id', $branchId)
            ->whereDate('business_date', $businessDate)
            ->get()
            ->map(fn (CashRegisterSession $s) => [
                'register_id' => $s->cash_register_id,
                'status' => $s->status,
                'opening_float_minor' => $s->opening_float_minor,
                'expected_cash_minor' => $s->expected_cash_minor ?? $s->expectedCashMinor(),
                'counted_cash_minor' => $s->counted_cash_minor,
                'variance_minor' => $s->variance_minor,
            ])->all();

        return [
            'branch_id' => $branchId,
            'business_date' => $businessDate,
            'invoices_issued' => $invoices->where('status', '!=', 'voided')->count(),
            'invoices_voided' => $invoices->where('status', 'voided')->count(),
            'gross_subtotal_minor' => (int) $invoices->where('status', '!=', 'voided')->sum('subtotal_minor'),
            'discounts_minor' => (int) $invoices->where('status', '!=', 'voided')->sum('discount_minor'),
            'service_charge_minor' => (int) $invoices->where('status', '!=', 'voided')->sum('service_charge_minor'),
            'vat_minor' => (int) $invoices->where('status', '!=', 'voided')->sum('vat_minor'),
            'net_total_minor' => (int) $invoices->where('status', '!=', 'voided')->sum('total_minor'),
            'collected_minor' => (int) $payments->sum('amount_minor'),
            'payments_by_method' => $byMethod,
            'cash_sessions' => $sessions,
        ];
    }
}
