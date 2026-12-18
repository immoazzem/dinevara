<?php

namespace App\Modules\Ordering\Events;

use App\Modules\Ordering\Models\ServiceRequest;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Waiter call / bill request created, acknowledged or completed. */
class ServiceRequestChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public bool $afterCommit = true;

    public function __construct(public readonly ServiceRequest $request) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("tenant.{$this->request->tenant_id}.branch.{$this->request->branch_id}"),
            new PrivateChannel("qr-session.{$this->request->table_session_id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'service.request';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'request_id' => $this->request->id,
            'type' => $this->request->type,
            'status' => $this->request->status,
            'table_session_id' => $this->request->table_session_id,
        ];
    }
}
