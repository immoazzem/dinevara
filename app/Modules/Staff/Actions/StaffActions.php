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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Staff operations core (P3-05a, plan section 9): planned
 * shifts and self clock-in/out.
 *
 * Concurrency contract: every keyed write first takes the
 * canonical staff identity gate for its tenant idempotency
 * key, then locks the subject membership row, so one key
 * names one staff operation across shifts and clock in/out
 * (even for different members), concurrent shift creation
 * cannot overlap, attendance sessions cannot overlap a
 * closed session, and concurrent clock-ins cannot open two
 * sessions; the partial unique index on open sessions is
 * the final database guard. Authorisation always precedes
 * idempotency replay, and a replayed key with a different
 * payload conflicts instead of silently returning another
 * operation.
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

        try {
            return DB::transaction(function () use ($actor, $branch, $member, $plannedStart, $plannedEnd, $idempotencyKey, $hash) {
                $this->lockStaffIdentityGate($branch->tenant_id, $idempotencyKey);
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
                $this->assertStaffIdentityFree($branch->tenant_id, $idempotencyKey, 'shift');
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
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }
            // A direct/orphan row can squat the key without
            // taking the gate: reread the committed identity
            // after rollback and replay/conflict cleanly,
            // reauthorising first so a member suspended while
            // queued on the unique index gets no readback.
            $this->authorize($actor, $branch, 'staff.shifts.manage');
            $this->validateLockedMember(
                TenantMembership::withoutTenantScope()->findOrFail($member->id),
                $branch,
            );
            $existing = Shift::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null && hash_equals($existing->payload_hash, $hash)) {
                return $existing;
            }
            if ($this->staffIdentityExists($branch->tenant_id, $idempotencyKey)) {
                throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different staff operation.']);
            }
            throw $e;
        }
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

        try {
            return DB::transaction(function () use ($actor, $branch, $shift, $at, $idempotencyKey, $hash) {
                $this->lockStaffIdentityGate($branch->tenant_id, $idempotencyKey);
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
                $this->assertStaffIdentityFree($branch->tenant_id, $idempotencyKey, 'clock_in');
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
                // A clock-in opens an open-ended interval, so
                // it overlaps any recorded session that ends
                // after it — inside it or backdated before it —
                // and any partial session with no recorded end.
                // Touching a recorded end is not an overlap.
                // Historical sessions before recorded ones are
                // corrections (adjustment flow), not clock-ins.
                $overlapsClosed = AttendanceSession::withoutTenantScope()
                    ->where('membership_id', $member->id)
                    ->where(function ($query) use ($at) {
                        $query->where('clocked_out_at', '>', $at->utc())
                            ->orWhereNull('clocked_out_at');
                    })
                    ->exists();
                if ($overlapsClosed) {
                    throw ValidationException::withMessages(['attendance' => 'This clock-in overlaps a recorded attendance session.']);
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
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }
            $this->authorize($actor, $branch, null);
            $existing = AttendanceSession::withoutTenantScope()
                ->where('tenant_id', $branch->tenant_id)
                ->where('clock_in_idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null && hash_equals($existing->clock_in_payload_hash, $hash)) {
                return $existing;
            }
            if ($this->staffIdentityExists($branch->tenant_id, $idempotencyKey)) {
                throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different staff operation.']);
            }
            if (AttendanceSession::withoutTenantScope()->where('membership_id', $actor->id)->where('status', 'open')->exists()) {
                throw ValidationException::withMessages(['attendance' => 'You are already clocked in.']);
            }
            throw $e;
        }
    }

    public function clockOut(
        TenantMembership $actor,
        CarbonImmutable $at,
        string $idempotencyKey,
    ): AttendanceSession {
        $this->assertKey($idempotencyKey);
        // Fresh-actor authorisation before the identity gate,
        // so a suspended member cannot replay a clock-out.
        $fresh = TenantMembership::withoutTenantScope()->findOrFail($actor->id);
        $this->assertTenantContext($fresh->tenant_id);
        if (! $fresh->isActive()) {
            throw new AuthorizationException('Your membership is not active.');
        }
        $hash = $this->hash([
            'op' => 'attendance.clock_out', 'membership_id' => $fresh->id,
            'at' => $at->utc()->toIso8601String(),
        ]);

        try {
            return DB::transaction(function () use ($actor, $at, $idempotencyKey, $hash) {
                $member = TenantMembership::withoutTenantScope()->findOrFail($actor->id);
                $this->lockStaffIdentityGate($member->tenant_id, $idempotencyKey);
                // Lock the membership row after the gate
                // (canonical order); authorisation is rechecked
                // on the fresh row, so a member suspended while
                // queued cannot clock out or replay.
                $member = TenantMembership::withoutTenantScope()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $this->assertTenantContext($member->tenant_id);
                if (! $member->isActive()) {
                    throw new AuthorizationException('Your membership is not active.');
                }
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
                $this->assertStaffIdentityFree($member->tenant_id, $idempotencyKey, 'clock_out');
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
                // The closing interval may not cross into a
                // later recorded (or partial, end-less) session;
                // touching its start is allowed. This also
                // guards a directly recorded partial-open
                // session that predates a closed interval.
                $overlapsClosed = AttendanceSession::withoutTenantScope()
                    ->where('membership_id', $member->id)
                    ->whereKeyNot($session->id)
                    ->where('clocked_in_at', '<', $at->utc())
                    ->where(function ($query) use ($session) {
                        $query->where('clocked_out_at', '>', $session->clocked_in_at)
                            ->orWhereNull('clocked_out_at');
                    })
                    ->exists();
                if ($overlapsClosed) {
                    throw ValidationException::withMessages(['at' => 'This clock-out overlaps a recorded attendance session.']);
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
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }
            $member = TenantMembership::withoutTenantScope()->findOrFail($actor->id);
            $this->assertTenantContext($member->tenant_id);
            if (! $member->isActive()) {
                throw new AuthorizationException('Your membership is not active.');
            }
            $existing = AttendanceSession::withoutTenantScope()
                ->where('tenant_id', $member->tenant_id)
                ->where('clock_out_idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null && hash_equals((string) $existing->clock_out_payload_hash, $hash)) {
                return $existing;
            }
            if ($this->staffIdentityExists($member->tenant_id, $idempotencyKey)) {
                throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different staff operation.']);
            }
            throw $e;
        }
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

    /**
     * Canonical staff identity gate: one tenant idempotency
     * key names ONE staff operation — shift create, clock-in
     * or clock-out. Every keyed entry point takes this
     * advisory gate before any membership/shift/session lock
     * and holds it to commit, so a same-key rival (including
     * another member, whose membership lock would not
     * serialise) is waited out and then replayed/conflicted
     * from the committed identity instead of colliding on a
     * unique index. PostgreSQL advisory xact lock; SQLite
     * serialises writers.
     */
    private function lockStaffIdentityGate(int $tenantId, string $idempotencyKey): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::select(
            'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
            ["dinevara-staff-identity:{$tenantId}:{$idempotencyKey}"],
        );
    }

    /**
     * Squatting guard: the key must not already name a
     * different staff operation in this tenant. Callers hold
     * the identity gate, so the check cannot race a
     * concurrent claim through these actions.
     */
    private function assertStaffIdentityFree(int $tenantId, string $idempotencyKey, string $except): void
    {
        foreach (['shift', 'clock_in', 'clock_out', 'clock_event'] as $kind) {
            if ($kind !== $except && $this->staffIdentityKindExists($tenantId, $idempotencyKey, $kind)) {
                throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different staff operation.']);
            }
        }
    }

    private function staffIdentityExists(int $tenantId, string $idempotencyKey): bool
    {
        foreach (['shift', 'clock_in', 'clock_out', 'clock_event'] as $kind) {
            if ($this->staffIdentityKindExists($tenantId, $idempotencyKey, $kind)) {
                return true;
            }
        }

        return false;
    }

    private function staffIdentityKindExists(int $tenantId, string $idempotencyKey, string $kind): bool
    {
        [$table, $column] = match ($kind) {
            'shift' => ['shifts', 'idempotency_key'],
            'clock_in' => ['attendance_sessions', 'clock_in_idempotency_key'],
            'clock_out' => ['attendance_sessions', 'clock_out_idempotency_key'],
            default => ['clock_events', 'idempotency_key'],
        };
        if (! Schema::hasTable($table)) {
            return false;
        }

        return DB::table($table)
            ->where('tenant_id', $tenantId)
            ->where($column, $idempotencyKey)
            ->exists();
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['23505', '23000'], true)
            || str_contains($e->getMessage(), 'UNIQUE constraint failed');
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
