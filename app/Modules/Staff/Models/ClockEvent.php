<?php

namespace App\Modules\Staff\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Immutable clock in/out event (P3-05a, plan section 9).
 * Corrections are adjustment records layered over events in
 * a later slice; the original event is never edited.
 *
 * @property int $branch_id
 * @property int $membership_id
 * @property int $attendance_session_id
 * @property string $event_type
 * @property CarbonImmutable $occurred_at
 */
class ClockEvent extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'membership_id', 'attendance_session_id',
        'event_type', 'occurred_at', 'recorded_by_membership_id',
        'idempotency_key', 'payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
        ];
    }

    /** Append-only evidence; migration 000041 trigger mirrors this for bulk writes. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new RuntimeException('Clock events are append-only.'));
        static::deleting(fn () => throw new RuntimeException('Clock events are append-only.'));
    }

    /** @return BelongsTo<AttendanceSession, $this> */
    public function attendanceSession(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class);
    }
}
