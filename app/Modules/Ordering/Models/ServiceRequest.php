<?php

namespace App\Modules\Ordering\Models;

use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Ordering\Events\ServiceRequestChanged;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;

/**
 * A guest service request (waiter call or bill request). While one is
 * open for a session+type, repeated taps return the same row instead
 * of creating duplicates (spec: idempotent while open).
 */
class ServiceRequest extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'table_session_id', 'type', 'status', 'source',
        'acknowledged_by_membership_id', 'acknowledged_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'acknowledged_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'table_session_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['open', 'acknowledged'], true);
    }

    public static function openFor(TableSession $session, string $type, string $source = 'qr'): self
    {
        $existing = self::query()
            ->where('table_session_id', $session->id)
            ->where('type', $type)
            ->whereIn('status', ['open', 'acknowledged'])
            ->first();

        if ($existing) {
            return $existing;
        }

        try {
            $request = self::create([
                'tenant_id' => $session->tenant_id,
                'branch_id' => $session->branch_id,
                'table_session_id' => $session->id,
                'type' => $type,
                'status' => 'open',
                'source' => $source,
            ]);
        } catch (QueryException) {
            // Concurrent duplicate: the partial unique index kept
            // exactly one open request; return the winner.
            return self::query()
                ->where('table_session_id', $session->id)
                ->where('type', $type)
                ->whereIn('status', ['open', 'acknowledged'])
                ->firstOrFail();
        }

        ServiceRequestChanged::dispatch($request);

        return $request;
    }

    public function acknowledge(?TenantMembership $actor): self
    {
        if ($this->status === 'open') {
            $this->forceFill([
                'status' => 'acknowledged',
                'acknowledged_by_membership_id' => $actor?->id,
                'acknowledged_at' => now(),
            ])->save();
            ServiceRequestChanged::dispatch($this);
        }

        return $this;
    }

    public function complete(?TenantMembership $actor): self
    {
        if ($this->isOpen()) {
            $this->forceFill([
                'status' => 'done',
                'acknowledged_by_membership_id' => $this->acknowledged_by_membership_id ?? $actor?->id,
                'acknowledged_at' => $this->acknowledged_at ?? now(),
                'completed_at' => now(),
            ])->save();
            ServiceRequestChanged::dispatch($this);
        }

        return $this;
    }
}
