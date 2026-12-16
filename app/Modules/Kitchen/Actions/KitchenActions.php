<?php

namespace App\Modules\Kitchen\Actions;

use App\Modules\Kitchen\Models\KitchenTicket;
use App\Modules\Kitchen\Models\KitchenTicketItem;
use App\Modules\Ordering\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kitchen flow (spec 8.3): firing creates one ticket per station;
 * ticket items move queued -> preparing -> ready -> served and roll the
 * order fulfilment forward.
 */
class KitchenActions
{
    /** @return array<int, KitchenTicket> */
    public function fire(Order $order): array
    {
        $tickets = [];
        $byStation = $order->items()->whereNull('voided_at')->get()->groupBy('station');

        foreach ($byStation as $station => $items) {
            $ticket = KitchenTicket::create([
                'tenant_id' => $order->tenant_id,
                'branch_id' => $order->branch_id,
                'order_id' => $order->id,
                'table_session_id' => $order->table_session_id,
                'station' => $station,
                'status' => 'new',
                'fired_at' => now(),
            ]);

            foreach ($items as $item) {
                $ticket->items()->create([
                    'tenant_id' => $order->tenant_id,
                    'order_item_id' => $item->id,
                    'qty' => $item->qty,
                    'status' => 'queued',
                ]);
            }

            $tickets[] = $ticket;
        }

        return $tickets;
    }

    public function startItem(KitchenTicketItem $item): KitchenTicketItem
    {
        return $this->moveItem($item, 'preparing', ['queued'], 'started_at');
    }

    public function readyItem(KitchenTicketItem $item): KitchenTicketItem
    {
        return $this->moveItem($item, 'ready', ['queued', 'preparing'], 'ready_at');
    }

    public function serveItem(KitchenTicketItem $item): KitchenTicketItem
    {
        $item = $this->moveItem($item, 'served', ['ready'], null);
        $item->orderItem()->firstOrFail()->forceFill(['served_at' => now()])->save();

        return $item;
    }

    private function moveItem(KitchenTicketItem $item, string $to, array $from, ?string $stamp): KitchenTicketItem
    {
        return DB::transaction(function () use ($item, $to, $from, $stamp) {
            $locked = KitchenTicketItem::query()->lockForUpdate()->findOrFail($item->id);

            if (! in_array($locked->status, $from, true)) {
                throw ValidationException::withMessages(['status' => "Cannot move a {$locked->status} kitchen item to {$to}."]);
            }

            $locked->forceFill(array_filter(['status' => $to, $stamp => $stamp ? now() : null]))->save();
            $locked->orderItem()->firstOrFail()->forceFill(['fulfilment_status' => $to])->save();

            $ticket = $locked->ticket()->firstOrFail();
            $this->rollTicket($ticket);
            $ticket->order()->firstOrFail()->refreshFulfilment();

            return $locked;
        });
    }

    private function rollTicket(KitchenTicket $ticket): void
    {
        $statuses = $ticket->items()->pluck('status');
        $status = match (true) {
            $statuses->every(fn ($s) => $s === 'served') => 'completed',
            $statuses->every(fn ($s) => in_array($s, ['ready', 'served'], true)) => 'ready',
            $statuses->contains('preparing') || $statuses->contains('ready') => 'preparing',
            default => 'new',
        };

        $ticket->forceFill([
            'status' => $status,
            'ready_at' => $status === 'ready' ? ($ticket->ready_at ?? now()) : $ticket->ready_at,
            'completed_at' => $status === 'completed' ? now() : $ticket->completed_at,
        ])->save();
    }
}
