<?php

namespace App\Modules\Staff\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One clock-in/out pair (P3-05a). At most one open session
 * per membership (partial unique index). The business date
 * is fixed at clock-in; an after-midnight clock-out closes
 * the same session on the same business date.
 *
 * @property int $branch_id
 * @property int $membership_id
 * @property int|null $shift_id
 * @property CarbonImmutable $business_date
 * @property string $status
 * @property CarbonImmutable $clocked_in_at
 * @property CarbonImmutable|null $clocked_out_at
 */
class AttendanceSession extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'membership_id', 'shift_id',
        'business_date', 'status', 'clocked_in_at', 'clocked_out_at',
        'clock_in_idempotency_key', 'clock_in_payload_hash',
        'clock_out_idempotency_key', 'clock_out_payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'immutable_date',
            'clocked_in_at' => 'immutable_datetime',
            'clocked_out_at' => 'immutable_datetime',
        ];
    }

    /** Derived worked minutes; open sessions measure to $asOf (default now). */
    public function workedMinutes(?CarbonImmutable $asOf = null): int
    {
        $end = $this->clocked_out_at ?? $asOf ?? CarbonImmutable::now();

        return max(0, (int) $this->clocked_in_at->diffInMinutes($end));
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<TenantMembership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(TenantMembership::class, 'membership_id');
    }

    /** @return BelongsTo<Shift, $this> */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /** @return HasMany<ClockEvent, $this> */
    public function clockEvents(): HasMany
    {
        return $this->hasMany(ClockEvent::class);
    }
}
