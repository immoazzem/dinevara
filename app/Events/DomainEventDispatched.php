<?php

namespace App\Events;

use App\Models\DomainEventOutbox;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DomainEventDispatched
{
    use Dispatchable, SerializesModels;

    public function __construct(public DomainEventOutbox $outbox) {}
}
