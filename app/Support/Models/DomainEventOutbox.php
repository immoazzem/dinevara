<?php

namespace App\Support\Models;

use App\Modules\Platform\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DomainEventOutbox extends Model
{
    protected $table = 'domain_event_outbox';

    protected $fillable = [
        'tenant_id', 'event_type', 'aggregate_type', 'aggregate_id',
        'payload', 'status', 'attempts', 'available_at', 'dispatched_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'dispatched_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
