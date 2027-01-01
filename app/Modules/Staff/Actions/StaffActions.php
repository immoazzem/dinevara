<?php

namespace App\Modules\Staff\Actions;

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Modules\Staff\Models\AttendanceSession;
use App\Modules\Staff\Models\ClockEvent;
use App\Modules\Staff\Models\Shift;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use App\Support\OutboxRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff operations core (P3-05a, plan section 9): planned
 * shifts and self clock-in/out.
 *
 * Concurrency contract: every write locks the subject
 * membership row first, so concurrent shift creation cannot
 * overlap and concurrent clock-ins cannot open two sessions;
 * the partial unique index on open sessions is the final
 * database guard. Authorisation always precedes idempotency
 * replay, and a replayed key with a different payload
 * conflicts instead of silently returning another operation.
 *
 * Corrections/adjustments, staff sales attribution and
 * payroll exports are later P3-05 slices.
 */
class StaffActions
{
    public function __construct(private readonly OutboxRecorder $outbox) {}

    public function createShift(
        TenantMembership $actor,
        Branch $branch,
        TenantMembership $member,
        CarbonImmutable $plannedStart,
        CarbonImmutable $plannedEnd,
        string $idempotencyKey,
    ): Shift {
        $branch = $this->freshBranch($branch);
        $actor = $this->authorize($actor, $branch, 'staff.shifts.manage');
        $this->assertKey($idempotencyKey);
        if ($plannedEnd <= $plannedStart) {
            throw ValidationException::withMessages(['planned_end_at' => 'Shift end must be after its start.']);
        }
        if ($plannedStart->diffInMinutes($plannedEnd) > 24 * 60) {
            throw ValidationException::withMessages(['planned_end_at' => 'A shift cannot be longer than 24 hours.']);
        }
        $hash = $this->hash([
            'op' => 'shift.create', 'branch_id' => $branch->id, 'membership_id' => $member->id,
            'start' => $plannedStart->utc()->toIso8601String(), 'end' => $plannedEnd->utc()->toIso8601String(),
        ]);

        return DB::transaction(function () use ($actor, $branch, $member, $plannedStart, $plannedEnd, $idempotencyKey, $hash) {
            // Lock actor + subject memberships in id order and
            // recheck the actor under the lock: a manager
            // suspended while queued cannot create or replay.
            $locked = $this->lockMemberships([$actor->id, $member->id]);
            $actor = $this->reauthorizeLocked($locked[$actor->id], $branch, 'staff.shifts.manage');
            $member = $this->validateLockedMember($locked[$member->id], $branch);
            $existing = Shift::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                if (! hash_equals($existing->payload_hash, $hash)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for a different shift.']);
                }

                return $existing;
            }
            $overlap = Shift::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('membership_id', $member->id)
                ->where('status', 'scheduled')
                ->where('planned_start_at', '<', $plannedEnd->utc())
                ->where('planned_end_at', '>', $plannedStart->utc())
                ->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['planned_start_at' => 'This member already has an overlapping shift.']);
            }
            $shift = Shift::create([
                'tenant_id' => $branch->tenant_id,
                'branch_id' => $branch->id,
                'membership_id' => $member->id,
                'business_date' => BusinessDate::forBranch($branch, $plannedStart),
                'planned_start_at' => $plannedStart->utc(),
                'planned_end_at' => $plannedEnd->utc(),
                'status' => 'scheduled',
                'created_by_membership_id' => $actor->id,
                'idempotency_key' => $idempotencyKey,
                'payload_hash' => $hash,
            ]);
            $this->outbox->record('shift.scheduled', 'shift', $shift->id, [
                'branch_id' => $branch->id, 'membership_id' => $member->id,
                'business_date' => $shift->business_date->toDateString(),
            ], $branch->tenant_id);

            return $shift;
        });
    }

    public function cancelShift(TenantMembership $actor, Shift $shift, ?string $reason = null): Shift
    {
        $branch = $this->freshBranch(Branch::withoutTenantScope()->findOrFail($shift->branch_id));
        $actor = $this->authorize($actor, $branch, 'staff.shifts.manage');

        return DB::transaction(function () use ($actor, $branch, $shift, $reason) {
            // Membership before shift: the canonical order
            // clock-in uses, so cancel cannot deadlock it.
            $locked = $this->lockMemberships([$actor->id]);
            $actor = $this->reauthorizeLocked($locked[$actor->id], $branch, 'staff.shifts.manage');
            $shift = Shift::withoutTenantScope()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
            if ($shift->status === 'cancelled') {
                return $shift;
            }
            if ($shift->attendanceSessions()->exists()) {
                throw ValidationException::withMessages(['shift_id' => 'A shift with recorded attendance cannot be cancelled.']);
            }
            $shift->update([
                'status' => 'cancelled',
                'cancelled_by_membership_id' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);
            $this->outbox->record('shift.cancelled', 'shift', $shift->id, [
                'branch_id' => $shift->branch_id, 'membership_id' => $shift->membership_id,
            ], $shift->tenant_id);

            return $shift;
        });
    }

    public function clockIn(
        TenantMembership $actor,
        Branch $branch,
        ?Shift $shift,
        CarbonImmutable $at,
        string $idempotencyKey,
    ): AttendanceSession {
        $branch = $this->freshBranch($branch);
        $actor = $this->authorize($actor, $branch, null);
        $this->assertKey($idempotencyKey);
        $hash = $this->hash([
            'op' => 'attendance.clock_in', 'branch_id' => $branch->id, 'membership_id' => $actor->id,
            'shift_id' => $shift?->id, 'at' => $at->utc()->toIso8601String(),
        ]);

        return DB::transaction(function () use ($actor, $branch, $shift, $at, $idempotencyKey, $hash) {
            $locked = $this->lockMemberships([$actor->id]);
            $member = $this->reauthorizeLocked($locked[$actor->id], $branch, null);
            $existing = AttendanceSession::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('clock_in_idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                if (! hash_equals($existing->clock_in_payload_hash, $hash)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for a different clock-in.']);
                }

                return $existing;
            }
            if ($shift !== null) {
                $shift = Shift::withoutTenantScope()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
                if ($shift->tenant_id !== $branch->tenant_id
                    || $shift->branch_id !== $branch->id
                    || $shift->membership_id !== $member->id
                    || $shift->status !== 'scheduled') {
                    throw ValidationException::withMessages(['shift_id' => 'This shift does not belong to you at this branch.']);
                }
            }
            $open = AttendanceSession::withoutTenantScope()
                ->where('membership_id', $member->id)
                ->where('status', 'open')
                ->exists();
            if ($open) {
                throw ValidationException::withMessages(['attendance' => 'You are already clocked in.']);
            }
            $session = AttendanceSession::create([
                'tenant_id' => $branch->tenant_id,
                'branch_id' => $branch->id,
                'membership_id' => $member->id,
                'shift_id' => $shift?->id,
                'business_date' => BusinessDate::forBranch($branch, $at),
                'status' => 'open',
                'clocked_in_at' => $at->utc(),
                'clock_in_idempotency_key' => $idempotencyKey,
                'clock_in_payload_hash' => $hash,
            ]);
            ClockEvent::create([
                'tenant_id' => $branch->tenant_id,
                'branch_id' => $branch->id,
                'membership_id' => $member->id,
                'attendance_session_id' => $session->id,
                'event_type' => 'in',
                'occurred_at' => $at->utc(),
                'recorded_by_membership_id' => $member->id,
                'idempotency_key' => $idempotencyKey,
                'payload_hash' => $hash,
            ]);
            $this->outbox->record('attendance.clocked_in', 'attendance_session', $session->id, [
                'branch_id' => $branch->id, 'membership_id' => $member->id,
                'business_date' => $session->business_date->toDateString(),
            ], $branch->tenant_id);

            return $session;
        });
    }

    public function clockOut(
        TenantMembership $actor,
        CarbonImmutable $at,
        string $idempotencyKey,
    ): AttendanceSession {
        $this->assertKey($idempotencyKey);

        return DB::transaction(function () use ($actor, $at, $idempotencyKey) {
            // Lock the membership row first (canonical order);
            // authorisation is rechecked on the fresh row, so a
            // member suspended while queued cannot clock out.
            $member = TenantMembership::withoutTenantScope()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertTenantContext($member->tenant_id);
            if (! $member->isActive()) {
                throw new AuthorizationException('Your membership is not active.');
            }
            $hash = $this->hash([
                'op' => 'attendance.clock_out', 'membership_id' => $member->id,
                'at' => $at->utc()->toIso8601String(),
            ]);
            $existing = AttendanceSession::withoutTenantScope()
                ->where('tenant_id', $member->tenant_id)
                ->where('clock_out_idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                if (! hash_equals((string) $existing->clock_out_payload_hash, $hash)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for a different clock-out.']);
                }

                return $existing;
            }
            $session = AttendanceSession::withoutTenantScope()
                ->where('membership_id', $member->id)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();
            if ($session === null) {
                throw ValidationException::withMessages(['attendance' => 'You are not clocked in.']);
            }
            if ($at->utc() <= $session->clocked_in_at) {
                throw ValidationException::withMessages(['at' => 'Clock-out must be after clock-in.']);
            }
            $session->update([
                'status' => 'closed',
                'clocked_out_at' => $at->utc(),
                'clock_out_idempotency_key' => $idempotencyKey,
                'clock_out_payload_hash' => $hash,
            ]);
            ClockEvent::create([
                'tenant_id' => $session->tenant_id,
                'branch_id' => $session->branch_id,
                'membership_id' => $member->id,
                'attendance_session_id' => $session->id,
                'event_type' => 'out',
                'occurred_at' => $at->utc(),
                'recorded_by_membership_id' => $member->id,
                'idempotency_key' => $idempotencyKey,
                'payload_hash' => $hash,
            ]);
            $this->outbox->record('attendance.clocked_out', 'attendance_session', $session->id, [
                'branch_id' => $session->branch_id, 'membership_id' => $member->id,
                'business_date' => $session->business_date->toDateString(),
                'worked_minutes' => $session->workedMinutes(),
            ], $session->tenant_id);

            return $session;
        });
    }

    private function freshBranch(Branch $branch): Branch
    {
        $fresh = Branch::withoutTenantScope()->findOrFail($branch->id);
        $this->assertTenantContext($fresh->tenant_id);

        return $fresh;
    }

    private function assertTenantContext(int $tenantId): void
    {
        $contextTenantId = app(TenantContext::class)->id();
        if ($contextTenantId !== null && $contextTenantId !== $tenantId) {
            throw new AuthorizationException('Tenant context does not match this branch.');
        }
    }

    /**
     * Fresh-actor authorisation: reload the membership, check
     * tenant, active status, branch pin and (when given) the
     * role ability. Runs before any idempotency replay.
     */
    private function authorize(TenantMembership $actor, Branch $branch, ?string $ability): TenantMembership
    {
        $fresh = TenantMembership::withoutTenantScope()->findOrFail($actor->id);
        if ($fresh->tenant_id !== $branch->tenant_id || ! $fresh->isActive()) {
            throw new AuthorizationException('Your membership is not active for this tenant.');
        }
        if ($fresh->branch_id !== null && $fresh->branch_id !== $branch->id) {
            throw new AuthorizationException('You are assigned to another branch.');
        }
        if ($ability !== null && ! RolePermissions::allows($fresh, $ability)) {
            throw new AuthorizationException('You do not have permission for this action.');
        }

        return $fresh;
    }

    /**
     * Lock membership rows in id order (canonical first lock
     * for every staff write).
     *
     * @param  list<int>  $ids
     * @return array<int, TenantMembership>
     */
    private function lockMemberships(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $locked = [];
        foreach ($ids as $id) {
            $locked[$id] = TenantMembership::withoutTenantScope()->whereKey($id)->lockForUpdate()->firstOrFail();
        }

        return $locked;
    }

    private function reauthorizeLocked(TenantMembership $fresh, Branch $branch, ?string $ability): TenantMembership
    {
        if ($fresh->tenant_id !== $branch->tenant_id || ! $fresh->isActive()) {
            throw new AuthorizationException('Your membership is not active for this tenant.');
        }
        if ($fresh->branch_id !== null && $fresh->branch_id !== $branch->id) {
            throw new AuthorizationException('You are assigned to another branch.');
        }
        if ($ability !== null && ! RolePermissions::allows($fresh, $ability)) {
            throw new AuthorizationException('You do not have permission for this action.');
        }

        return $fresh;
    }

    private function validateLockedMember(TenantMembership $locked, Branch $branch): TenantMembership
    {
        if ($locked->tenant_id !== $branch->tenant_id) {
            throw ValidationException::withMessages(['membership_id' => 'This member belongs to another tenant.']);
        }
        if (! $locked->isActive()) {
            throw ValidationException::withMessages(['membership_id' => 'This member is not active.']);
        }
        if ($locked->branch_id !== null && $locked->branch_id !== $branch->id) {
            throw ValidationException::withMessages(['membership_id' => 'This member is assigned to another branch.']);
        }

        return $locked;
    }

    private function assertKey(string $key): void
    {
        if (trim($key) === '' || strlen($key) > 191 || str_starts_with($key, 'internal:')) {
            throw ValidationException::withMessages(['idempotency_key' => 'A valid idempotency key is required.']);
        }
    }

    /** @param array<string, mixed> $payload */
    private function hash(array $payload): string
    {
        return hash('sha256', (string) json_encode($payload));
    }
}
