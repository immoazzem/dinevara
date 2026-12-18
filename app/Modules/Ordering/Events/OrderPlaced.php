<?php

namespace App\Modules\Ordering\Events;

use App\Modules\Ordering\Models\Order;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Broadcast after commit: staff boards and the guest's tracking page refresh from authoritative state. */
class OrderPlaced implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public bool $afterCommit = true;

    public function __construct(public readonly Order $order) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel("tenant.{$this->order->tenant_id}.branch.{$this->order->branch_id}")];

        if ($this->order->table_session_id) {
            $channels[] = new PrivateChannel("qr-session.{$this->order->table_session_id}");
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'order.placed';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'order_id' => $this->order->id,
            'channel' => $this->order->channel,
            'table_session_id' => $this->order->table_session_id,
        ];
    }
}
