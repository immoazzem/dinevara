<?php

namespace App\Modules\Kitchen\Events;

use App\Modules\Kitchen\Models\KitchenTicket;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Kitchen progress changed: KDS, expo, floor and guest tracking refresh. */
class TicketUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public bool $afterCommit = true;

    public function __construct(public readonly KitchenTicket $ticket) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel("tenant.{$this->ticket->tenant_id}.branch.{$this->ticket->branch_id}")];

        if ($this->ticket->table_session_id) {
            $channels[] = new PrivateChannel("qr-session.{$this->ticket->table_session_id}");
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'ticket.updated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'ticket_id' => $this->ticket->id,
            'order_id' => $this->ticket->order_id,
            'status' => $this->ticket->status,
            'station' => $this->ticket->station,
        ];
    }
}
