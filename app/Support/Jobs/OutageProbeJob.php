<?php

namespace App\Support\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Test probe for Redis outage/recovery evidence: each execution increments
 * a counter in the database cache store, so tests can prove a queued job
 * survived an outage and ran exactly once after recovery.
 */
class OutageProbeJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $probeKey) {}

    public function handle(): void
    {
        $store = Cache::store('database');
        $store->put($this->probeKey, (int) $store->get($this->probeKey, 0) + 1, 3600);
    }
}
