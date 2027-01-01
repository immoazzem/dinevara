<?php

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Staff\Actions\StaffActions;
use App\Modules\Staff\Models\AttendanceSession;
use App\Modules\Staff\Models\ClockEvent;
use App\Modules\Staff\Models\Shift;
use App\Modules\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @return array<int, mixed> */
function staffWorld(): array
{
    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true, 'timezone' => 'Asia/Dhaka', 'business_day_cutoff' => '04:00:00']);
    $otherBranch = $tenant->branches()->create(['name' => 'Other', 'slug' => 'other', 'is_active' => true]);
    $members = [];
    foreach (['owner', 'manager', 'cashier', 'waiter', 'kitchen'] as $role) {
        $members[$role] = TenantMembership::factory()->create([
            'tenant_id' => $tenant->id, 'role' => $role, 'status' => 'active', 'branch_id' => $branch->id,
        ]);
    }
    $members['other_manager'] = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'manager', 'status' => 'active', 'branch_id' => $otherBranch->id,
    ]);
    $members['suspended'] = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'waiter', 'status' => 'suspended', 'branch_id' => $branch->id,
    ]);

    return [$tenant, $branch, $otherBranch, $members];
}

function dhaka(string $time): CarbonImmutable
{
    return CarbonImmutable::parse($time, 'Asia/Dhaka');
}

test('manager schedules an overnight shift on the business date of its start and overlap is rejected', function () {
    [$tenant, $branch, $otherBranch, $members] = staffWorld();
    $staff = app(StaffActions::class);

    // Cashier cannot manage shifts; other-branch manager cannot here.
    expect(fn () => $staff->createShift($members['cashier'], $branch, $members['waiter'], dhaka('2027-01-02 22:00'), dhaka('2027-01-03 06:00'), 'shift-1'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $staff->createShift($members['other_manager'], $branch, $members['waiter'], dhaka('2027-01-02 22:00'), dhaka('2027-01-03 06:00'), 'shift-1'))
        ->toThrow(AuthorizationException::class)
        ->and(Shift::query()->count())->toBe(0);

    $shift = $staff->createShift($members['manager'], $branch, $members['waiter'], dhaka('2027-01-02 22:00'), dhaka('2027-01-03 06:00'), 'shift-1');
    expect($shift->business_date->toDateString())->toBe('2027-01-02')
        ->and($shift->status)->toBe('scheduled');

    // Replay same key + payload returns the same shift; different payload conflicts.
    expect($staff->createShift($members['manager'], $branch, $members['waiter'], dhaka('2027-01-02 22:00'), dhaka('2027-01-03 06:00'), 'shift-1')->id)->toBe($shift->id)
        ->and(fn () => $staff->createShift($members['manager'], $branch, $members['waiter'], dhaka('2027-01-02 23:00'), dhaka('2027-01-03 06:00'), 'shift-1'))
        ->toThrow(ValidationException::class)
        // Overlapping shift for the same member is rejected, even at another branch.
        ->and(fn () => $staff->createShift($members['manager'], $branch, $members['waiter'], dhaka('2027-01-03 05:00'), dhaka('2027-01-03 13:00'), 'shift-2'))
        ->toThrow(ValidationException::class)
        // Back-to-back (touching) shift is allowed.
        ->and($staff->createShift($members['manager'], $branch, $members['waiter'], dhaka('2027-01-03 06:00'), dhaka('2027-01-03 14:00'), 'shift-3')->status)->toBe('scheduled')
        // Invalid window and suspended member rejected.
        ->and(fn () => $staff->createShift($members['manager'], $branch, $members['waiter'], dhaka('2027-01-04 10:00'), dhaka('2027-01-04 10:00'), 'shift-4'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $staff->createShift($members['manager'], $branch, $members['suspended'], dhaka('2027-01-04 10:00'), dhaka('2027-01-04 18:00'), 'shift-5'))
        ->toThrow(ValidationException::class);

    // Cancelling frees the slot; replaying the cancel is a no-op.
    $cancelled = $staff->cancelShift($members['manager'], $shift, 'Roster change');
    expect($cancelled->status)->toBe('cancelled')
        ->and($staff->cancelShift($members['manager'], $shift, 'Roster change')->status)->toBe('cancelled')
        ->and($staff->createShift($members['manager'], $branch, $members['waiter'], dhaka('2027-01-02 22:00'), dhaka('2027-01-03 06:00'), 'shift-6')->status)->toBe('scheduled');
});

test('clock in and out derive one session with immutable events across midnight', function () {
    [$tenant, $branch, $otherBranch, $members] = staffWorld();
    $staff = app(StaffActions::class);
    $shift = $staff->createShift($members['manager'], $branch, $members['waiter'], dhaka('2027-01-02 22:00'), dhaka('2027-01-03 06:00'), 'shift-night');

    // Suspended member cannot clock in; a shift belonging to someone else is refused.
    expect(fn () => $staff->clockIn($members['suspended'], $branch, null, dhaka('2027-01-02 21:55'), 'in-suspended'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $staff->clockIn($members['cashier'], $branch, $shift, dhaka('2027-01-02 21:55'), 'in-wrong'))
        ->toThrow(ValidationException::class)
        ->and(AttendanceSession::query()->count())->toBe(0);

    $session = $staff->clockIn($members['waiter'], $branch, $shift, dhaka('2027-01-02 21:55'), 'in-1');
    expect($session->status)->toBe('open')
        ->and($session->business_date->toDateString())->toBe('2027-01-02')
        ->and($session->shift_id)->toBe($shift->id);

    // Replay returns the same session; a second clock-in while open is rejected.
    expect($staff->clockIn($members['waiter'], $branch, $shift, dhaka('2027-01-02 21:55'), 'in-1')->id)->toBe($session->id)
        ->and(fn () => $staff->clockIn($members['waiter'], $branch, null, dhaka('2027-01-02 23:00'), 'in-2'))
        ->toThrow(ValidationException::class)
        // Clock-out at/before clock-in is rejected and the session stays open.
        ->and(fn () => $staff->clockOut($members['waiter'], dhaka('2027-01-02 21:55'), 'out-early'))
        ->toThrow(ValidationException::class)
        ->and($session->fresh()->status)->toBe('open');

    // Clock-out after midnight closes the same (previous business date) session.
    $closed = $staff->clockOut($members['waiter'], dhaka('2027-01-03 06:10'), 'out-1');
    expect($closed->status)->toBe('closed')
        ->and($closed->business_date->toDateString())->toBe('2027-01-02')
        ->and($closed->workedMinutes())->toBe(495)
        // Replay of the same clock-out returns the closed session; a fresh one fails.
        ->and($staff->clockOut($members['waiter'], dhaka('2027-01-03 06:10'), 'out-1')->id)->toBe($session->id)
        ->and(fn () => $staff->clockOut($members['waiter'], dhaka('2027-01-03 07:00'), 'out-2'))
        ->toThrow(ValidationException::class);

    // Events are immutable evidence: exactly one in, one out.
    $events = ClockEvent::query()->orderBy('id')->get();
    expect($events->pluck('event_type')->all())->toBe(['in', 'out'])
        ->and(fn () => $events[0]->update(['event_type' => 'out']))->toThrow(RuntimeException::class)
        ->and(fn () => $events[0]->delete())->toThrow(RuntimeException::class);

    // A shift with attendance cannot be cancelled afterwards.
    expect(fn () => $staff->cancelShift($members['manager'], $shift, 'Too late'))
        ->toThrow(ValidationException::class);
});

test('clock-in before the 04:00 cutoff belongs to the previous business date', function () {
    [$tenant, $branch, $otherBranch, $members] = staffWorld();
    $staff = app(StaffActions::class);

    $session = $staff->clockIn($members['kitchen'], $branch, null, dhaka('2027-01-03 03:30'), 'in-early');
    expect($session->business_date->toDateString())->toBe('2027-01-02');
    $staff->clockOut($members['kitchen'], dhaka('2027-01-03 05:30'), 'out-early');
    $next = $staff->clockIn($members['kitchen'], $branch, null, dhaka('2027-01-03 05:45'), 'in-next');
    expect($next->business_date->toDateString())->toBe('2027-01-03');
});

test('attendance sessions cannot overlap a closed session', function () {
    [$tenant, $branch, $otherBranch, $members] = staffWorld();
    $staff = app(StaffActions::class);

    $staff->clockIn($members['waiter'], $branch, null, dhaka('2027-01-02 09:00'), 'overlap-in-a');
    $staff->clockOut($members['waiter'], dhaka('2027-01-02 10:00'), 'overlap-out-a');

    // A backdated clock-in inside the closed interval is an
    // overlap even though no session is currently open.
    expect(fn () => $staff->clockIn($members['waiter'], $branch, null, dhaka('2027-01-02 09:30'), 'overlap-in-b'))
        ->toThrow(ValidationException::class)
        ->and(AttendanceSession::query()->count())->toBe(1)
        ->and(ClockEvent::query()->count())->toBe(2);

    // A backdated clock-in before that interval would create
    // an open-ended session overlapping the recorded interval
    // until some later clock-out, so it is rejected outright;
    // historical corrections belong to the adjustment flow.
    // Touching at the closed interval's end is not an overlap.
    expect(fn () => $staff->clockIn($members['waiter'], $branch, null, dhaka('2027-01-02 08:00'), 'overlap-in-c'))
        ->toThrow(ValidationException::class)
        ->and(AttendanceSession::query()->count())->toBe(1)
        ->and(ClockEvent::query()->count())->toBe(2)
        ->and($staff->clockIn($members['waiter'], $branch, null, dhaka('2027-01-02 10:00'), 'overlap-in-d')->status)->toBe('open');

    // A directly recorded partial-open session before a closed
    // interval still cannot clock out across into it; touching
    // the recorded start remains allowed.
    $staff->clockIn($members['kitchen'], $branch, null, dhaka('2027-01-02 09:00'), 'overlap-in-e');
    $staff->clockOut($members['kitchen'], dhaka('2027-01-02 10:00'), 'overlap-out-e');
    $partial = AttendanceSession::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'membership_id' => $members['kitchen']->id, 'shift_id' => null,
        'business_date' => '2027-01-02', 'status' => 'open',
        'clocked_in_at' => dhaka('2027-01-02 08:00')->utc(), 'clocked_out_at' => null,
        'clock_in_idempotency_key' => 'overlap-direct-in',
        'clock_in_payload_hash' => str_repeat('a', 64),
    ]);
    expect(fn () => $staff->clockOut($members['kitchen'], dhaka('2027-01-02 09:30'), 'overlap-out-f'))
        ->toThrow(ValidationException::class)
        ->and($partial->fresh()->status)->toBe('open')
        ->and($staff->clockOut($members['kitchen'], dhaka('2027-01-02 09:00'), 'overlap-out-f')->status)->toBe('closed');
});

test('one staff idempotency key names one operation across shifts and clock events', function () {
    [$tenant, $branch, $otherBranch, $members] = staffWorld();
    $staff = app(StaffActions::class);

    $shift = $staff->createShift($members['manager'], $branch, $members['waiter'], dhaka('2027-01-02 09:00'), dhaka('2027-01-02 17:00'), 'staff-shared-key');
    expect(fn () => $staff->clockIn($members['waiter'], $branch, $shift, dhaka('2027-01-02 09:00'), 'staff-shared-key'))
        ->toThrow(ValidationException::class)
        ->and(AttendanceSession::query()->count())->toBe(0);

    $session = $staff->clockIn($members['waiter'], $branch, $shift, dhaka('2027-01-02 09:00'), 'staff-in-key');
    // Reusing the clock-in key to clock out must be a clean
    // identity conflict, not a clock_events unique-key failure.
    expect(fn () => $staff->clockOut($members['waiter'], dhaka('2027-01-02 17:00'), 'staff-in-key'))
        ->toThrow(ValidationException::class)
        ->and($session->fresh()->status)->toBe('open')
        ->and(ClockEvent::query()->count())->toBe(1);

    $staff->clockOut($members['waiter'], dhaka('2027-01-02 17:00'), 'staff-out-key');
    expect(fn () => $staff->createShift($members['manager'], $branch, $members['waiter'], dhaka('2027-01-03 09:00'), dhaka('2027-01-03 17:00'), 'staff-out-key'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $staff->clockIn($members['waiter'], $branch, null, dhaka('2027-01-03 09:00'), 'staff-out-key'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $staff->createShift($members['manager'], $branch, $members['waiter'], dhaka('2027-01-03 09:00'), dhaka('2027-01-03 17:00'), 'staff-in-key'))
        ->toThrow(ValidationException::class)
        ->and(Shift::query()->count())->toBe(1)
        ->and(AttendanceSession::query()->count())->toBe(1)
        ->and(ClockEvent::query()->count())->toBe(2);
});

function staffRaceChild(string $dir, string $name, callable $worker): int
{
    $pid = pcntl_fork();
    if ($pid === 0) {
        try {
            DB::purge();
            DB::reconnect();
            file_put_contents("{$dir}/{$name}.pid", (string) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
            staffRaceWaitFile("{$dir}/{$name}.go");
            $result = $worker();
            file_put_contents("{$dir}/{$name}.txt", $result ?? 'done');
        } catch (Throwable $e) {
            file_put_contents("{$dir}/{$name}.txt", 'error:'.$e->getMessage());
        }
        exit(0);
    }

    return $pid;
}

function staffRaceWaitFile(string $path, int $timeoutSeconds = 30): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    while (microtime(true) < $deadline) {
        if (file_exists($path)) {
            return true;
        }
        usleep(20_000);
    }

    return false;
}

/**
 * Holder locks the membership row; workers queue behind it in
 * start order (pg_blocking_pids proof), then all race.
 *
 * @param  array<int, callable(): ?string>  $workers
 * @return array{list<string>, list<bool>}
 */
function staffRaceRun(int $membershipId, array $workers, ?callable $holderLock = null): array
{
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-staff-race-'.getmypid().'-'.Str::random(8);
    mkdir($dir, 0777, true);
    $holder = staffRaceChild($dir, 'holder', function () use ($dir, $membershipId, $holderLock) {
        DB::beginTransaction();
        if ($holderLock !== null) {
            $holderLock();
        } else {
            DB::table('tenant_memberships')->where('id', $membershipId)->lockForUpdate()->first();
        }
        file_put_contents("{$dir}/locked", '1');
        staffRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $pids = [];
    foreach ($workers as $i => $worker) {
        $pids[$i] = staffRaceChild($dir, "worker{$i}", $worker);
    }
    DB::reconnect();
    touch("{$dir}/holder.go");
    staffRaceWaitFile("{$dir}/locked");
    $blocked = [];
    foreach ($workers as $i => $worker) {
        touch("{$dir}/worker{$i}.go");
        $blocked[$i] = false;
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $backendPid = @file_get_contents("{$dir}/worker{$i}.pid");
            if ($backendPid !== false && $backendPid !== '') {
                $row = DB::selectOne('SELECT cardinality(pg_blocking_pids(?)) AS blockers', [(int) $backendPid]);
                if ((int) $row->blockers > 0) {
                    $blocked[$i] = true;
                    break;
                }
            }
            if (file_exists("{$dir}/worker{$i}.txt")) {
                break;
            }
            usleep(50_000);
        }
    }
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    $results = [];
    foreach ($workers as $i => $worker) {
        $results[] = (string) @file_get_contents("{$dir}/worker{$i}.txt");
    }
    DB::beginTransaction();

    return [$results, $blocked];
}

afterEach(function () {
    $tenantId = $GLOBALS['staff_race_tenant_id'] ?? null;
    if (! $tenantId) {
        return;
    }
    DB::commit();
    if (DB::connection()->getDriverName() === 'pgsql') {
        DB::statement('ALTER TABLE clock_events DISABLE TRIGGER clock_events_append_only');
    }
    foreach (['clock_events', 'attendance_sessions', 'shifts', 'domain_event_outbox', 'tenant_memberships', 'branches'] as $table) {
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
            DB::table($table)->where('tenant_id', $tenantId)->delete();
        }
    }
    if (DB::connection()->getDriverName() === 'pgsql') {
        DB::statement('ALTER TABLE clock_events ENABLE TRIGGER clock_events_append_only');
    }
    DB::table('tenants')->where('id', $tenantId)->delete();
    $GLOBALS['staff_race_tenant_id'] = null;
    DB::beginTransaction();
});

test('concurrent clock-ins yield one open session and concurrent overlapping shifts yield one shift', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
    [$tenant, $branch, $otherBranch, $members] = staffWorld();
    $GLOBALS['staff_race_tenant_id'] = $tenant->id;
    $waiterId = $members['waiter']->id;
    $managerId = $members['manager']->id;
    $branchId = $branch->id;
    $tenantId = $tenant->id;

    $clockIn = fn (string $key) => function () use ($tenantId, $branchId, $waiterId, $key) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenantId));
        $session = app(StaffActions::class)->clockIn(
            TenantMembership::withoutTenantScope()->findOrFail($waiterId),
            Branch::withoutTenantScope()->findOrFail($branchId),
            null,
            CarbonImmutable::parse('2027-01-02 21:55', 'Asia/Dhaka'),
            $key,
        );

        return 'done:'.$session->id;
    };
    [$results, $blocked] = staffRaceRun($waiterId, [$clockIn('race-in-a'), $clockIn('race-in-b')]);
    sort($results);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toStartWith('error:')
        ->and(AttendanceSession::query()->where('status', 'open')->count())->toBe(1)
        ->and(ClockEvent::query()->where('event_type', 'in')->count())->toBe(1);

    $createShift = fn (string $key) => function () use ($tenantId, $branchId, $waiterId, $managerId, $key) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenantId));
        $shift = app(StaffActions::class)->createShift(
            TenantMembership::withoutTenantScope()->findOrFail($managerId),
            Branch::withoutTenantScope()->findOrFail($branchId),
            TenantMembership::withoutTenantScope()->findOrFail($waiterId),
            CarbonImmutable::parse('2027-01-05 09:00', 'Asia/Dhaka'),
            CarbonImmutable::parse('2027-01-05 17:00', 'Asia/Dhaka'),
            $key,
        );

        return 'done:'.$shift->id;
    };
    [$results, $blocked] = staffRaceRun($waiterId, [$createShift('race-shift-a'), $createShift('race-shift-b')]);
    sort($results);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toStartWith('error:')
        ->and(Shift::query()->where('status', 'scheduled')->count())->toBe(1);
});

test('concurrent same-key clock-ins for different members serialise on the staff identity gate', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
    [$tenant, $branch, $otherBranch, $members] = staffWorld();
    $GLOBALS['staff_race_tenant_id'] = $tenant->id;
    $tenantId = $tenant->id;
    $branchId = $branch->id;
    $memberIds = [$members['waiter']->id, $members['kitchen']->id];

    $workers = array_map(fn (int $memberId) => function () use ($tenantId, $branchId, $memberId) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenantId));
        $session = app(StaffActions::class)->clockIn(
            TenantMembership::withoutTenantScope()->findOrFail($memberId),
            Branch::withoutTenantScope()->findOrFail($branchId),
            null,
            CarbonImmutable::parse('2027-01-02 09:00', 'Asia/Dhaka'),
            'race-shared-clock-key',
        );

        return 'done:'.$session->id;
    }, $memberIds);

    [$results, $blocked] = staffRaceRun($memberIds[0], $workers, function () use ($tenantId) {
        DB::select(
            'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
            ["dinevara-staff-identity:{$tenantId}:race-shared-clock-key"],
        );
    });
    sort($results);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toStartWith('error:This key was already used for a different clock-in.')
        ->and(AttendanceSession::query()->count())->toBe(1)
        ->and(ClockEvent::query()->count())->toBe(1);
});

test('migration 000041 rollback refuses while attendance evidence exists', function () {
    [$tenant, $branch, $otherBranch, $members] = staffWorld();
    $staff = app(StaffActions::class);
    $staff->clockIn($members['waiter'], $branch, null, dhaka('2027-01-02 09:00'), 'rollback-in');
    $migration = require database_path('migrations/2027_01_01_000041_create_staff_attendance_tables.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and(Schema::hasTable('clock_events'))->toBeTrue();

    if (DB::connection()->getDriverName() === 'pgsql') {
        expect(fn () => DB::transaction(fn () => DB::table('clock_events')->delete()))->toThrow(Throwable::class);
        DB::statement('DROP TRIGGER IF EXISTS clock_events_append_only ON clock_events');
    }
    DB::table('clock_events')->delete();
    DB::table('attendance_sessions')->delete();
    $migration->down();
    expect(Schema::hasTable('clock_events'))->toBeFalse()
        ->and(Schema::hasTable('attendance_sessions'))->toBeFalse()
        ->and(Schema::hasTable('shifts'))->toBeFalse();
    // Down/up are safe to repeat.
    $migration->down();
    $migration->up();
    $migration->up();
    expect(Schema::hasTable('clock_events'))->toBeTrue()
        ->and(Schema::hasTable('attendance_sessions'))->toBeTrue()
        ->and(Schema::hasTable('shifts'))->toBeTrue();
});
