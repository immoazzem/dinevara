<?php

namespace App\Modules\Ordering\Actions;

use App\Modules\Floor\Models\TableSession;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Order lifecycle transitions with optimistic-version guards (spec 8.1/8.8). */
class OrderActions
{
    public function accept(Order $order, int $expectedVersion): Order
    {
        return $this->transition($order, 'accepted', ['placed'], $expectedVersion);
    }

    public function complete(Order $order, int $expectedVersion): Order
    {
        return $this->transition($order, 'completed', ['placed', 'accepted'], $expectedVersion);
    }

    public function cancel(Order $order, int $expectedVersion, string $reason): Order
    {
        $order = $this->transition($order, 'cancelled', ['placed', 'accepted'], $expectedVersion);
        $order->recordEvent('cancelled', null, ['reason' => $reason]);

        return $order;
    }

    /** Void one item before it is served; served items need a refund path. */
    public function voidItem(OrderItem $item, string $reason): OrderItem
    {
        return DB::transaction(function () use ($item, $reason) {
            $locked = OrderItem::query()->lockForUpdate()->findOrFail($item->id);

            if ($locked->voided_at) {
                throw ValidationException::withMessages(['item' => 'Item is already voided.']);
            }
            if ($locked->fulfilment_status === 'served') {
                throw ValidationException::withMessages(['item' => 'A served item cannot be voided; use a refund.']);
            }

            $locked->forceFill(['voided_at' => now(), 'fulfilment_status' => 'voided'])->save();
            $order = $locked->order()->firstOrFail();
            $order->recordEvent('item_voided', null, ['order_item_id' => $locked->id, 'reason' => $reason]);
            $order->refreshFulfilment();

            return $locked;
        });
    }

    private function transition(Order $order, string $to, array $from, int $expectedVersion): Order
    {
        return DB::transaction(function () use ($order, $to, $from, $expectedVersion) {
            // Dining orders lock their table session before the
            // order row — the same order session invoicing,
            // issueForOrder and closure use — so cancellation
            // serializes against session issuance instead of
            // landing mid-invoice (QA round 3).
            $sessionId = Order::query()->whereKey($order->id)->value('table_session_id');
            if ($sessionId !== null) {
                TableSession::query()->lockForUpdate()->findOrFail($sessionId);
            }
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ((int) ($locked->table_session_id ?? 0) !== (int) ($sessionId ?? 0)) {
                throw ValidationException::withMessages(['order' => 'Order moved to another table session; please retry.']);
            }

            if ($locked->version !== $expectedVersion) {
                throw ValidationException::withMessages(['version' => 'This order changed on another screen. Refresh and try again.']);
            }
            if (! in_array($locked->order_status, $from, true)) {
                throw ValidationException::withMessages(['order_status' => "Cannot move a {$locked->order_status} order to {$to}."]);
            }
            if ($to === 'cancelled') {
                $this->guardCancellationFinanciallySettled($locked);
            }

            $locked->forceFill(['order_status' => $to, 'version' => $locked->version + 1])->save();
            $locked->recordEvent('status_changed', null, ['to' => $to]);

            return $locked;
        });
    }

    /**
     * Cancellation is not financial settlement (QA round 3): an
     * order whose items sit on a live invoice cannot be cancelled
     * until that invoice is voided (unpaid) or fully refunded
     * (paid). Voided and fully-refunded invoices are settled
     * history and do not block cancellation.
     */
    private function guardCancellationFinanciallySettled(Order $order): void
    {
        $liveStatuses = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->whereIn('invoice_lines.order_item_id', $order->items()->select('id'))
            ->whereNotIn('invoices.status', ['voided', 'refunded'])
            ->distinct()
            ->pluck('invoices.status');

        if ($liveStatuses->isEmpty()) {
            return;
        }
        if ($liveStatuses->intersect(['paid', 'partially_paid', 'partially_refunded'])->isNotEmpty()) {
            throw ValidationException::withMessages(['order' => 'This order is on a paid invoice; refund it in full before cancelling.']);
        }
        throw ValidationException::withMessages(['order' => 'This order is on a live invoice; void the invoice before cancelling.']);
    }
}
