<?php

namespace App\Support;

use App\Modules\Tenancy\TenantContext;
use App\Support\Models\DomainEventOutbox;

/**
 * Writes domain events into the outbox inside the caller's transaction.
 * The relay dispatches them only after the transaction commits, so
 * listeners never observe rolled-back work.
 */
class OutboxRecorder
{
    public function record(string $eventType, ?string $aggregateType = null, int|string|null $aggregateId = null, array $payload = [], ?int $tenantId = null): DomainEventOutbox
    {
        return DomainEventOutbox::create([
            // Explicit tenant for callers running outside a
            // tenant context (stock engine, sweeps).
            'tenant_id' => $tenantId ?? app(TenantContext::class)->id(),
            'event_type' => $eventType,
            'aggregate_type' => $aggregateType,
            'aggregate_id' => $aggregateId !== null ? (string) $aggregateId : null,
            'payload' => $payload,
            'status' => 'pending',
            'available_at' => now(),
        ]);
    }
}
