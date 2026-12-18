<?php

namespace App\Modules\Floor\Livewire;

use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\RolePermissions;
use App\Modules\Ordering\Models\ServiceRequest;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Interactive floor plan (P2B-04): tables positioned by zone with live
 * states (free, occupied, bill requested, settling, waiter called).
 * Session actions run from the plan: open, request bill, transfer,
 * close, and service-request handling. Polls as fallback; realtime
 * refreshes instantly when Reverb is connected.
 */
#[Layout('layouts.staff-wide')]
class FloorPlan extends Component
{
    public string $zone = 'all';

    public ?int $selectedTableId = null;

    public int $guestCount = 2;

    public ?int $transferToId = null;

    public ?int $mergeToId = null;

    public string $notice = '';

    public function setZone(string $zone): void
    {
        $this->zone = $zone;
    }

    public function selectTable(int $tableId): void
    {
        $this->authorizeFloor();
        $this->table($tableId); // branch-scoped existence check
        $this->selectedTableId = $tableId;
        $this->transferToId = null;
        $this->mergeToId = null;
        $this->notice = '';
    }

    private function actor(): mixed
    {
        return app(TenantContext::class)->membership();
    }

    /**
     * Server-side authorization for every floor-plan action: an
     * active membership with floor.session. Tables and requests
     * are resolved inside the membership's branch scope, so
     * client-modified ids cannot reach another branch or tenant.
     */
    private function authorizeFloor(): void
    {
        $membership = $this->actor();
        abort_unless($membership && RolePermissions::allows($membership, 'floor.session'), 403);
    }

    /**
     * The plan always shows exactly one branch: the membership's
     * branch when bound, otherwise the tenant's main branch.
     * Without this, an unbound owner would see every branch's
     * tables stacked on the same coordinates.
     */
    private function branch(): ?Branch
    {
        $context = app(TenantContext::class);

        return $context->branch()
            ?? Branch::query()->where('slug', 'main')->first()
            ?? Branch::query()->orderBy('id')->first();
    }

    private function table(int $id): DiningTable
    {
        return DiningTable::query()
            ->where('branch_id', $this->branch()?->id)
            ->findOrFail($id);
    }

    private function request(int $id): ServiceRequest
    {
        return ServiceRequest::query()
            ->whereHas('session', fn ($q) => $q->where('branch_id', $this->branch()?->id))
            ->findOrFail($id);
    }

    public function openSession(): void
    {
        $this->authorizeFloor();
        if (! $this->selectedTableId) {
            return;
        }

        try {
            app(TableSessionActions::class)->open($this->table($this->selectedTableId), max(1, $this->guestCount), $this->actor(), 'staff');
            $this->notice = 'Table opened.';
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? 'Could not open the table.';
        }
    }

    public function requestBill(): void
    {
        $this->authorizeFloor();
        $session = $this->selectedTableId ? $this->table($this->selectedTableId)->activeSession() : null;
        if (! $session) {
            return;
        }

        try {
            app(TableSessionActions::class)->requestBill($session, $this->actor());
            ServiceRequest::openFor($session->fresh(), 'bill', 'staff');
            $this->notice = 'Bill requested.';
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? 'Could not request the bill.';
        }
    }

    public function transferSession(): void
    {
        $this->authorizeFloor();
        $session = $this->selectedTableId ? $this->table($this->selectedTableId)->activeSession() : null;
        if (! $session || ! $this->transferToId) {
            return;
        }

        try {
            app(TableSessionActions::class)->transfer($session, $this->table($this->transferToId), $this->actor());
            $this->selectedTableId = $this->transferToId;
            $this->transferToId = null;
            $this->notice = 'Session transferred.';
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? 'Transfer failed.';
        }
    }

    public function closeSession(): void
    {
        $this->authorizeFloor();
        $session = $this->selectedTableId ? $this->table($this->selectedTableId)->activeSession() : null;
        if (! $session) {
            return;
        }

        try {
            app(TableSessionActions::class)->close($session, $this->actor());
            $this->notice = 'Table closed.';
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? 'Could not close the table.';
        }
    }

    public function acknowledgeRequest(int $requestId): void
    {
        $this->authorizeFloor();
        $this->request($requestId)->acknowledge($this->actor());
    }

    public function completeRequest(int $requestId): void
    {
        $this->authorizeFloor();
        $this->request($requestId)->complete($this->actor());
    }

    /**
     * Merge the selected table's session into another occupied
     * table's session: orders, tickets and billing move with the
     * orders; the source session closes as merged_out and its
     * guests' QR authorization is revoked.
     */
    public function mergeSession(): void
    {
        $this->authorizeFloor();
        $session = $this->selectedTableId ? $this->table($this->selectedTableId)->activeSession() : null;
        $target = $this->mergeToId ? $this->table($this->mergeToId)->activeSession() : null;
        if (! $session || ! $target) {
            return;
        }

        try {
            app(TableSessionActions::class)->merge($session, $target, $this->actor());
            $this->selectedTableId = $this->mergeToId;
            $this->mergeToId = null;
            $this->notice = 'Sessions merged.';
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? 'Merge failed.';
        }
    }

    public function render()
    {
        $context = app(TenantContext::class);
        $branch = $this->branch();

        $tables = DiningTable::query()
            ->when($branch, fn ($q) => $q->where('branch_id', $branch->id))
            ->with(['sessions' => fn ($q) => $q->whereIn('status', TableSession::ACTIVE_STATUSES)
                ->with(['orders.items', 'table'])])
            ->orderBy('name')
            ->get();

        $sessionIds = $tables->flatMap->sessions->pluck('id');
        $requests = ServiceRequest::query()
            ->whereIn('table_session_id', $sessionIds)
            ->whereIn('status', ['open', 'acknowledged'])
            ->orderBy('created_at')
            ->get()
            ->groupBy('table_session_id');

        $zones = $tables->pluck('zone')->filter()->unique()->values();

        $selected = $this->selectedTableId ? $tables->firstWhere('id', $this->selectedTableId) : null;

        return view('livewire.floor.plan', [
            'tables' => $tables,
            'zones' => $zones,
            'requestsBySession' => $requests,
            'selected' => $selected,
            'freeTables' => $tables->filter(fn (DiningTable $t) => $t->sessions->isEmpty()),
            'occupiedTables' => $tables->filter(fn (DiningTable $t) => $t->sessions->isNotEmpty() && $t->id !== $this->selectedTableId),
            'realtimeChannel' => $branch ? "tenant.{$context->get()->id}.branch.{$branch->id}" : '',
            'branch' => $branch,
        ]);
    }
}
