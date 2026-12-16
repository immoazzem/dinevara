<?php

use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

function floorWorld(): array
{
    $tenant = Tenant::factory()->create();
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    app(TenantContext::class)->set($tenant);
    $table = DiningTable::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'T1', 'seats' => 4]);

    return [$tenant, $branch, $table];
}

test('a table can have only one active session', function () {
    [, , $table] = floorWorld();
    $actions = app(TableSessionActions::class);

    $session = $actions->open($table, 3, null);
    expect($session->status)->toBe('open')
        ->and($table->fresh()->status_cache)->toBe('occupied');

    expect(fn () => $actions->open($table, 2, null))->toThrow(ValidationException::class);
});

test('transfer moves the session and records events', function () {
    [$tenant, $branch, $table] = floorWorld();
    $actions = app(TableSessionActions::class);
    $target = DiningTable::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'T2', 'seats' => 2]);

    $session = $actions->open($table, 2, null);
    $moved = $actions->transfer($session, $target, null);

    expect($moved->table_id)->toBe($target->id)
        ->and($table->fresh()->status_cache)->toBe('free')
        ->and($target->fresh()->status_cache)->toBe('occupied')
        ->and($moved->events()->pluck('event')->all())->toBe(['opened', 'transferred']);
});

test('merge closes the source and combines guests', function () {
    [$tenant, $branch, $table] = floorWorld();
    $actions = app(TableSessionActions::class);
    $table2 = DiningTable::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'T2']);

    $a = $actions->open($table, 2, null);
    $b = $actions->open($table2, 3, null);
    $merged = $actions->merge($a, $b, null);

    expect($merged->guest_count)->toBe(5)
        ->and($a->fresh()->status)->toBe('closed')
        ->and($merged->events()->where('event', 'merged_in')->exists())->toBeTrue()
        ->and($a->fresh()->events()->where('event', 'merged_out')->exists())->toBeTrue();
});

test('session lifecycle transitions are guarded', function () {
    [, , $table] = floorWorld();
    $actions = app(TableSessionActions::class);

    $session = $actions->open($table, 2, null);
    $session = $actions->requestBill($session, null);
    expect($session->status)->toBe('bill_requested');

    $session = $actions->beginSettling($session, null);
    $session = $actions->close($session, null);
    expect($session->status)->toBe('closed')
        ->and($table->fresh()->status_cache)->toBe('free');

    expect(fn () => $actions->requestBill($session, null))->toThrow(ValidationException::class);
});

test('qr tokens are hashed at rest and verifiable', function () {
    [, , $table] = floorWorld();

    $plain = $table->generateQrToken();

    expect($table->fresh()->qr_token_hash)->not->toBe($plain)
        ->and($table->verifyQrToken($plain))->toBeTrue()
        ->and($table->verifyQrToken('wrong-token'))->toBeFalse();
});

test('business date respects the 04:00 cut-off', function () {
    [, $branch] = floorWorld();

    expect(BusinessDate::forBranch($branch, CarbonImmutable::parse('2026-12-16 03:30', 'Asia/Dhaka')))->toBe('2026-12-15')
        ->and(BusinessDate::forBranch($branch, CarbonImmutable::parse('2026-12-16 04:00', 'Asia/Dhaka')))->toBe('2026-12-16')
        ->and(BusinessDate::forBranch($branch, CarbonImmutable::parse('2026-12-16 23:00', 'Asia/Dhaka')))->toBe('2026-12-16');
});

test('tables and sessions are tenant isolated', function () {
    [$tenantA, , $tableA] = floorWorld();
    app(TableSessionActions::class)->open($tableA, 2, null);

    $tenantB = Tenant::factory()->create();
    app(TenantContext::class)->set($tenantB);

    expect(DiningTable::query()->count())->toBe(0)
        ->and(TableSession::query()->count())->toBe(0);
});
