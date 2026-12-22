<?php

namespace App\Modules\Floor\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaitlistEntry extends Model
{
    use BelongsToTenant;

    public const STATUSES = ['waiting', 'notified', 'seated', 'expired', 'cancelled'];

    protected $fillable = [
        'tenant_id', 'branch_id', 'reservation_id', 'name', 'phone',
        'party_size', 'status', 'quoted_wait_minutes', 'notified_at',
        'seated_table_session_id',
    ];

    protected function casts(): array
    {
        return [
            'party_size' => 'integer',
            'notified_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function seatedSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'seated_table_session_id');
    }
}
