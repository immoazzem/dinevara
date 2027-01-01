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
 * Planned shift (P3-05a, plan section 9). Belongs to the
 * business date of its planned start, so an overnight shift
 * stays on one business date. Cancellation is a status with
 * attribution, never a delete.
 *
 * @property int $branch_id
 * @property int $membership_id
 * @property CarbonImmutable $business_date
 * @property CarbonImmutable $planned_start_at
 * @property CarbonImmutable $planned_end_at
 * @property string $status
 */
class Shift extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'membership_id', 'business_date',
        'planned_start_at', 'planned_end_at', 'status',
        'created_by_membership_id', 'cancelled_by_membership_id',
        'cancelled_at', 'cancellation_reason',
        'idempotency_key', 'payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'immutable_date',
            'planned_start_at' => 'immutable_datetime',
            'planned_end_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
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

    /** @return HasMany<AttendanceSession, $this> */
    public function attendanceSessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class);
    }
}
