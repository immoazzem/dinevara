<?php

namespace App\Support\Console\Commands;

use App\Support\Events\DomainEventDispatched;
use App\Support\Models\DomainEventOutbox;
use Illuminate\Console\Command;

class RelayDomainEventOutbox extends Command
{
    protected $signature = 'outbox:relay {--limit=100}';

    protected $description = 'Dispatch pending domain events from the outbox';

    public function handle(): int
    {
        $pending = DomainEventOutbox::query()
            ->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        foreach ($pending as $row) {
            DomainEventDispatched::dispatch($row);
            $row->update([
                'status' => 'dispatched',
                'attempts' => $row->attempts + 1,
                'dispatched_at' => now(),
            ]);
        }

        $this->info("Dispatched {$pending->count()} outbox event(s).");

        return self::SUCCESS;
    }
}
