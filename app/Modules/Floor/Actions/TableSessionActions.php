<?php

namespace App\Modules\Floor\Actions;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Kitchen\Models\KitchenTicket;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Table session lifecycle (spec 8.2): open -> bill_requested -> settling
 * -> closed, cancelled for no-order sessions. One active session per
 * table, enforced transactionally with row locks. Transfers and merges
 * are explained by append-only events, never by rewriting history.
 */
class TableSessionActions
{
    public function open(DiningTable $table, int $guestCount, ?TenantMembership $actor, string $source = 'staff'): TableSession
    {
        return DB::transaction(function () use ($table, $guestCount, $actor, $source) {
            $locked = DiningTable::query()->lockForUpdate()->findOrFail($table->id);

            if ($locked->activeSession()) {
                throw ValidationException::withMessages(['table_id' => "Table {$locked->name} already has an active session."]);
            }

            $session = TableSession::create([
                'tenant_id' => $locked->tenant_id,
                'branch_id' => $locked->branch_id,
                'table_id' => $locked->id,
                'business_date' => BusinessDate::forBranch($locked->branch()->firstOrFail()),
                'status' => 'open',
                'guest_count' => max(1, $guestCount),
                'opened_by_membership_id' => $actor?->id,
                'opened_at' => now(),
                'source' => $source,
            ]);
            $session->recordEvent('opened', null, $locked->id, $actor?->id);
            $locked->refreshStatusCache();

            return $session;
        });
    }

    public function transfer(TableSession $session, DiningTable $to, ?TenantMembership $actor): TableSession
    {
        return DB::transaction(function () use ($session, $to, $actor) {
            $locked = TableSession::query()->lockForUpdate()->findOrFail($session->id);
            $target = DiningTable::query()->lockForUpdate()->findOrFail($to->id);

            if (! $locked->isActive()) {
                throw ValidationException::withMessages(['session' => 'Only an active session can transfer.']);
            }
            if ($target->branch_id !== $locked->branch_id) {
                throw ValidationException::withMessages(['table_id' => 'Transfer target must be in the same branch.']);
            }
            if ($target->activeSession()) {
                throw ValidationException::withMessages(['table_id' => "Table {$target->name} is occupied."]);
            }

            $from = $locked->table_id;
            $locked->forceFill(['table_id' => $target->id, 'version' => $locked->version + 1])->save();
            $locked->recordEvent('transferred', $from, $target->id, $actor?->id);
            DiningTable::find($from)?->refreshStatusCache();
            $target->refreshStatusCache();

            return $locked;
        });
    }

    /**
     * Merge $source into $target: orders move to the target session and the
     * source closes with a merged_out event (orders relation arrives with
     * the Ordering module; the move is applied there via the same event).
     */
    public function merge(TableSession $source, TableSession $target, ?TenantMembership $actor): TableSession
    {
        return DB::transaction(function () use ($source, $target, $actor) {
            $src = TableSession::query()->lockForUpdate()->findOrFail($source->id);
            $dst = TableSession::query()->lockForUpdate()->findOrFail($target->id);

            if (! $src->isActive() || ! $dst->isActive() || $src->id === $dst->id) {
                throw ValidationException::withMessages(['session' => 'Both sessions must be active and different to merge.']);
            }
            if ($src->branch_id !== $dst->branch_id) {
                throw ValidationException::withMessages(['session' => 'Sessions must be in the same branch to merge.']);
            }

            // Financial integrity: an issued invoice stays attached
            // to its session, so merging would strand its balance
            // on a closed session. Reject merges involving issued
            // (non-voided) invoices — unpaid, partially paid or
            // paid — until invoice transfer is supported. No
            // outstanding balance can be bypassed through a merge.
            $hasIssuedInvoice = Invoice::query()
                ->whereIn('table_session_id', [$src->id, $dst->id])
                ->where('status', '!=', 'voided')
                ->exists();
            if ($hasIssuedInvoice) {
                throw ValidationException::withMessages(['session' => 'Sessions with issued invoices cannot be merged. Settle or void the invoices first.']);
            }

            $orderIds = $src->orders()->pluck('id');
            $src->orders()->update(['table_session_id' => $dst->id]);
            // Kitchen tickets follow their orders so expo grouping,
            // fulfilment and billing stay attached to the target.
            KitchenTicket::query()
                ->whereIn('order_id', $orderIds)
                ->update(['table_session_id' => $dst->id]);

            $dst->forceFill(['guest_count' => $dst->guest_count + $src->guest_count, 'version' => $dst->version + 1])->save();
            $dst->recordEvent('merged_in', $src->table_id, $dst->table_id, $actor?->id, ['source_session_id' => $src->id]);

            $src->forceFill(['status' => 'closed', 'closed_at' => now(), 'version' => $src->version + 1])->save();
            $src->recordEvent('merged_out', $src->table_id, $dst->table_id, $actor?->id, ['target_session_id' => $dst->id]);
            DiningTable::find($src->table_id)?->refreshStatusCache();

            return $dst;
        });
    }

    public function requestBill(TableSession $session, ?TenantMembership $actor): TableSession
    {
        return $this->transition($session, 'bill_requested', ['open'], 'bill_requested', $actor);
    }

    public function beginSettling(TableSession $session, ?TenantMembership $actor): TableSession
    {
        return $this->transition($session, 'settling', ['open', 'bill_requested'], 'settling', $actor);
    }

    /**
     * Spec 8.2 + v1 release corrective (2026-12-22): a session
     * closes normally only when fulfilment is terminal, every
     * chargeable item is covered by valid (non-voided) invoice
     * lines, and those invoices are settled. Checking only
     * existing unpaid invoices let a served session with
     * uninvoiced items close and strand the revenue. The session
     * row lock serializes this check against concurrent order
     * placement (PlaceOrder locks the session), invoicing
     * (BillingActions locks the session) and invoice voiding
     * (voidInvoice locks the session), so coverage cannot change
     * between check and closure. A manager (or owner) may
     * override explicitly, with a mandatory recorded reason.
     */
    public function close(TableSession $session, ?TenantMembership $actor, bool $managerOverride = false, ?string $overrideReason = null): TableSession
    {
        return DB::transaction(function () use ($session, $actor, $managerOverride, $overrideReason) {
            $locked = TableSession::query()->lockForUpdate()->findOrFail($session->id);

            if (! $locked->isActive()) {
                throw ValidationException::withMessages(['session' => 'Session is not active.']);
            }

            if ($managerOverride && ! in_array($actor?->role, ['owner', 'manager'], true)) {
                throw ValidationException::withMessages(['session' => 'Only a manager or owner may override session close conditions.']);
            }

            if ($managerOverride && trim((string) $overrideReason) === '') {
                throw ValidationException::withMessages(['session' => 'A manager override requires a reason.']);
            }

            $uncovered = $locked->uncoveredChargeableItems();

            if (! $managerOverride && ! $locked->fulfilmentTerminal()) {
                throw ValidationException::withMessages(['session' => 'Kitchen fulfilment is not complete; the table stays open until everything is served.']);
            }

            if (! $managerOverride && $locked->hasUnpaidInvoices()) {
                throw ValidationException::withMessages(['session' => 'Session has unpaid invoices; settle or void them first.']);
            }

            if (! $managerOverride && $uncovered !== []) {
                $total = array_sum(array_column($uncovered, 'uncovered_minor'));
                throw ValidationException::withMessages(['session' => 'Session has uninvoiced chargeable items (৳'.number_format($total / 100, 2).' not covered by any invoice); invoice them before closing.']);
            }

            $locked->forceFill(['status' => 'closed', 'closed_at' => now(), 'version' => $locked->version + 1])->save();
            $locked->recordEvent('closed', $locked->table_id, null, $actor?->id, [
                'manager_override' => $managerOverride,
                'override_reason' => $managerOverride ? trim((string) $overrideReason) : null,
                'uncovered_items' => $managerOverride ? $uncovered : [],
            ]);
            DiningTable::find($locked->table_id)?->refreshStatusCache();

            return $locked;
        });
    }

    public function cancel(TableSession $session, ?TenantMembership $actor): TableSession
    {
        return DB::transaction(function () use ($session, $actor) {
            $locked = TableSession::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->orders()->exists()) {
                throw ValidationException::withMessages(['session' => 'A session with orders cannot be cancelled; close it instead.']);
            }

            $locked->forceFill(['status' => 'cancelled', 'closed_at' => now(), 'version' => $locked->version + 1])->save();
            $locked->recordEvent('cancelled', $locked->table_id, null, $actor?->id);
            DiningTable::find($locked->table_id)?->refreshStatusCache();

            return $locked;
        });
    }

    private function transition(TableSession $session, string $to, array $from, string $event, ?TenantMembership $actor): TableSession
    {
        return DB::transaction(function () use ($session, $to, $from, $event, $actor) {
            $locked = TableSession::query()->lockForUpdate()->findOrFail($session->id);

            if (! in_array($locked->status, $from, true)) {
                throw ValidationException::withMessages(['session' => "Cannot move a {$locked->status} session to {$to}."]);
            }

            $locked->forceFill(['status' => $to, 'version' => $locked->version + 1])->save();
            $locked->recordEvent($event, $locked->table_id, $locked->table_id, $actor?->id);

            return $locked;
        });
    }
}
