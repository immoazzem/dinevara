<?php

namespace App\Modules\Ordering\Actions;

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
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->version !== $expectedVersion) {
                throw ValidationException::withMessages(['version' => 'This order changed on another screen. Refresh and try again.']);
            }
            if (! in_array($locked->order_status, $from, true)) {
                throw ValidationException::withMessages(['order_status' => "Cannot move a {$locked->order_status} order to {$to}."]);
            }

            $locked->forceFill(['order_status' => $to, 'version' => $locked->version + 1])->save();
            $locked->recordEvent('status_changed', null, ['to' => $to]);

            return $locked;
        });
    }
}
