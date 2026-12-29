<?php

namespace App\Modules\Kitchen\Actions;

use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Inventory\Actions\StockActions;
use App\Modules\Kitchen\Events\TicketUpdated;
use App\Modules\Kitchen\Models\KitchenTicket;
use App\Modules\Kitchen\Models\KitchenTicketItem;
use App\Modules\Menu\Models\BranchProduct;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kitchen flow (spec 8.3): firing creates one ticket per station;
 * ticket items move queued -> preparing -> ready -> served and roll the
 * order fulfilment forward.
 */
class KitchenActions
{
    public function __construct(private readonly StockActions $stock) {}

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
        return $this->moveItem($item, 'served', ['ready'], null);
    }

    /** Serve every ready item of a ticket (expo "serve all"). */
    public function serveTicket(KitchenTicket $ticket): KitchenTicket
    {
        foreach ($ticket->items()->where('status', 'ready')->get() as $item) {
            $this->serveItem($item);
        }

        return $ticket->fresh();
    }

    /** Bump a ticket's priority so it sorts to the top of its station board. */
    public function bumpPriority(KitchenTicket $ticket): KitchenTicket
    {
        $ticket->forceFill(['priority' => $ticket->priority + 1])->save();

        return $ticket;
    }

    /**
     * 86 a product at a branch: immediately unavailable on POS, QR and
     * the public menu. Already-placed items are unaffected (spec 8.3).
     */
    public function eightySix(Product $product, Branch $branch): void
    {
        BranchProduct::updateOrCreate(
            ['tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id, 'product_id' => $product->id],
            ['is_available' => false],
        );
    }

    public function restore(Product $product, Branch $branch): void
    {
        BranchProduct::updateOrCreate(
            ['tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id, 'product_id' => $product->id],
            ['is_available' => true],
        );
    }

    private function moveItem(KitchenTicketItem $item, string $to, array $from, ?string $stamp): KitchenTicketItem
    {
        return DB::transaction(function () use ($item, $to, $from, $stamp) {
            // Lock hierarchy session -> order -> order item ->
            // ticket item (QA round 5 P1-3): the old ticket-item
            // first lock inverted issuance/voidItem's order ->
            // item order and could deadlock KDS against billing.
            $orderItemId = KitchenTicketItem::query()->whereKey($item->id)->value('order_item_id');
            $orderId = OrderItem::query()->whereKey($orderItemId)->value('order_id');
            $sessionId = Order::query()->whereKey($orderId)->value('table_session_id');
            if ($sessionId !== null) {
                TableSession::query()->lockForUpdate()->findOrFail($sessionId);
            }
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $orderItem = OrderItem::query()->lockForUpdate()->findOrFail($orderItemId);
            $locked = KitchenTicketItem::query()->lockForUpdate()->findOrFail($item->id);

            // Stale tickets are not actionable (QA round 5):
            // voided items and cancelled orders reject kitchen
            // transitions instead of resurrecting fulfilment.
            if ($orderItem->voided_at !== null) {
                throw ValidationException::withMessages(['status' => 'This item was voided and cannot be prepared.']);
            }
            if ($order->order_status === 'cancelled') {
                throw ValidationException::withMessages(['status' => 'This order was cancelled and cannot be prepared.']);
            }
            if ($to === 'served' && $locked->status === 'served' && $orderItem->fulfilment_status === 'served') {
                // Exactly-once retry (plan 3.2): a retried serve
                // finds the existing deduction and returns it —
                // never a second deduction. A historical item
                // served before the stock engine (served, no
                // deduction) is a no-op: it must not deduct
                // today's stock for a past serve.
                $this->stock->postDeductionForServe($order, $orderItem);

                return $locked;
            }
            if (! in_array($locked->status, $from, true)) {
                throw ValidationException::withMessages(['status' => "Cannot move a {$locked->status} kitchen item to {$to}."]);
            }

            if ($to === 'served') {
                // Atomic serve + deduction (plan 3.2): the FEFO
                // deduction posts inside this same transaction,
                // after the session -> order -> item -> ticket
                // locks above. Strict-mode shortage throws here
                // and rolls the whole serve back: no state where
                // an item is served but undeducted, or deducted
                // but not served. This is the only served
                // transition in the codebase (serveItem and
                // serveTicket both funnel through moveItem).
                $this->stock->postDeductionForServe($order, $orderItem);
            }

            $locked->forceFill(array_filter(['status' => $to, $stamp => $stamp ? now() : null]))->save();
            $orderItem->forceFill(array_filter([
                'fulfilment_status' => $to,
                'served_at' => $to === 'served' ? now() : null,
            ]))->save();

            $ticket = $locked->ticket()->firstOrFail();
            $this->rollTicket($ticket);
            $order->refreshFulfilment();

            TicketUpdated::dispatch($ticket->fresh());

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
