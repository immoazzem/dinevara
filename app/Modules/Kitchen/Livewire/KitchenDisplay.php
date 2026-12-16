<?php

namespace App\Modules\Kitchen\Livewire;

use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Kitchen\Models\KitchenTicket;
use App\Modules\Kitchen\Models\KitchenTicketItem;
use App\Modules\Tenancy\TenantContext;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Basic kitchen display: open tickets grouped by station, tap to advance. */
#[Layout('layouts.staff-wide')]
class KitchenDisplay extends Component
{
    public function advance(int $ticketItemId): void
    {
        $item = KitchenTicketItem::query()->findOrFail($ticketItemId);
        $actions = app(KitchenActions::class);

        match ($item->status) {
            'queued' => $actions->startItem($item),
            'preparing' => $actions->readyItem($item),
            'ready' => $actions->serveItem($item),
            default => null,
        };
    }

    public function render()
    {
        $branchId = app(TenantContext::class)->branch()?->id;

        $tickets = KitchenTicket::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereIn('status', ['new', 'preparing', 'ready'])
            ->with(['items.orderItem.modifiers', 'order', 'tableSession.table'])
            ->orderBy('fired_at')
            ->get()
            ->groupBy('station');

        return view('livewire.kitchen.display', ['ticketsByStation' => $tickets]);
    }
}
