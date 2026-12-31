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
            // Lock hierarchy session -> order -> item (QA round 4
            // P1-2): the old item-first lock conflicted with
            // issuance's order -> item order and could deadlock
            // against concurrent billing.
            $orderId = OrderItem::query()->whereKey($item->id)->value('order_id');
            $sessionId = Order::query()->whereKey($orderId)->value('table_session_id');
            if ($sessionId !== null) {
                TableSession::query()->lockForUpdate()->findOrFail($sessionId);
            }
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $locked = OrderItem::query()->lockForUpdate()->findOrFail($item->id);
            if ((int) $locked->order_id !== (int) $orderId) {
                throw ValidationException::withMessages(['item' => 'Item moved to another order; please retry.']);
            }

            if ($locked->voided_at) {
                throw ValidationException::withMessages(['item' => 'Item is already voided.']);
            }
            if ($locked->fulfilment_status === 'served') {
                throw ValidationException::withMessages(['item' => 'A served item cannot be voided; use a refund.']);
            }
            if ($order->order_status === 'cancelled') {
                throw ValidationException::withMessages(['item' => 'Items on a cancelled order cannot be voided.']);
            }
            // Same financial guard as whole-order cancellation:
            // an item on a live invoice cannot be voided out from
            // under the bill — void the invoice (unpaid) or refund
            // it (paid) first, otherwise the guest is charged for
            // voided food (QA round 4 P1-2).
            $covering = DB::table('invoice_lines')
                ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
                ->where('invoice_lines.order_item_id', $locked->id)
                ->where('invoices.status', '!=', 'voided')
                ->distinct()
                ->get(['invoices.id', 'invoices.status', 'invoices.balance_minor_cache', 'invoices.paid_minor_cache']);
            // Zero-net settled history does not block (QA round
            // 5 P2): a fully refunded invoice (balance zero, net
            // paid zero) has already made the guest whole, and
            // voiding the invoice itself is impossible because
            // payment/refund history is immutable. Any invoice
            // still holding money or a collectible balance does
            // block, with an accurate next step.
            // Credit/write-off settlement leaves paid cache at
            // zero with no balance; its status still blocks, so
            // settled history is never voided as if refunded.
            $blocking = $covering->first(fn ($invoice) => (int) $invoice->balance_minor_cache > 0 || (int) $invoice->paid_minor_cache > 0
                || in_array($invoice->status, ['paid', 'partially_paid', 'partially_refunded', 'written_off'], true));
            if ($blocking !== null) {
                throw ValidationException::withMessages(['item' => (int) $blocking->paid_minor_cache > 0
                    ? 'This item is on a paid invoice; refund it in full before voiding the item.'
                    : 'This item is on a live invoice; void the invoice before voiding the item.']);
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
        // Balance + payment/refund history decide, never status
        // alone (QA round 4 P1-1): a partially collected invoice
        // whose collected cash was refunded still has money
        // outstanding even though its history contains a refund.
        $invoices = DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->whereIn('invoice_lines.order_item_id', $order->items()->select('id'))
            ->where('invoices.status', '!=', 'voided')
            ->distinct()
            ->get(['invoices.id', 'invoices.status', 'invoices.total_minor', 'invoices.balance_minor_cache', 'invoices.paid_minor_cache']);

        foreach ($invoices as $invoice) {
            if ((int) $invoice->total_minor === 0) {
                // Zero-total settled invoice: no positive refund
                // is possible; direct the cashier to void it.
                throw ValidationException::withMessages(['order' => 'This order is on a zero-total invoice; void the invoice before cancelling.']);
            }
            if ((int) $invoice->balance_minor_cache > 0) {
                throw ValidationException::withMessages(['order' => 'This order has an outstanding invoice balance; collect it or void the invoice before cancelling.']);
            }
            if ((int) $invoice->paid_minor_cache > 0
                || in_array($invoice->status, ['paid', 'partially_paid', 'partially_refunded', 'written_off'], true)) {
                throw ValidationException::withMessages(['order' => 'This order is on a paid invoice; refund it in full before cancelling.']);
            }
            // Balance zero and net paid zero with a positive
            // total means fully refunded: settled history.
        }
    }
}
