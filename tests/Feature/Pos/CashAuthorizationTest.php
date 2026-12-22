<?php

use App\Modules\Billing\Actions\CashActions;
use App\Modules\Billing\Models\CashMovement;
use App\Modules\Billing\Models\CashRegister;
use App\Modules\Billing\Models\CashRegisterSession;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Pos\Livewire\CashPanel;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\ScreenshotSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 2C round-4 regressions: cash register authorization
 * (spec section 10). Cashiers open and count; movements and
 * close-out are manager/owner controls; the Z-report is
 * restricted. Denied operations leave financial records
 * unchanged, and branch-assigned staff cannot touch another
 * branch's register.
 */
function caWorld(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    $branch = Branch::where('slug', 'main')->firstOrFail();
    $otherBranch = Branch::where('slug', 'banani')->firstOrFail();

    return [$tenant, $branch, $otherBranch];
}

function caActAs(Tenant $tenant, string $role, ?Branch $assignedBranch, Branch $operatingBranch): TenantMembership
{
    $membership = TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create([
            'name' => 'CA '.$role, 'email' => 'ca-'.$role.'-'.Str::random(6).'@test.local', 'password' => 'password',
        ])->id,
        'role' => $role,
        'status' => 'active',
        'branch_id' => $assignedBranch?->id,
    ]);
    $context = app(TenantContext::class);
    $context->set($tenant);
    $context->setMembership($membership);
    $context->setBranch($operatingBranch);

    return $membership;
}

function caRegister(Branch $branch): CashRegister
{
    return CashRegister::create(['tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id, 'name' => 'CA Counter '.Str::random(4)]);
}

test('waiter cannot open, move, count, close or view the z-report', function () {
    [$tenant, $branch] = caWorld();
    $manager = caActAs($tenant, 'manager', $branch, $branch);
    $session = app(CashActions::class)->openRegister(caRegister($branch), 50000, $manager);
    $movementsBefore = CashMovement::query()->count();

    caActAs($tenant, 'waiter', $branch, $branch);
    $component = Livewire::test(CashPanel::class)
        ->assertSee('Cash register operations are handled by a cashier or manager')
        ->assertDontSee('Z-report');

    expect(fn () => $component->instance()->openRegister())->toThrow(HttpException::class);
    expect(fn () => $component->instance()->recordMovement())->toThrow(HttpException::class);
    expect(fn () => $component->instance()->recordCount())->toThrow(HttpException::class);
    expect(fn () => $component->instance()->closeRegister())->toThrow(HttpException::class);

    $fresh = $session->fresh();
    expect($fresh->status)->toBe('open')
        ->and($fresh->counted_cash_minor)->toBeNull()
        ->and(CashMovement::query()->count())->toBe($movementsBefore);
});

test('cashier can open and count but cannot record movements, close or view the z-report', function () {
    [$tenant, $branch] = caWorld();
    // Close the seeded demo session so the cashier opens their own.
    $seedManager = caActAs($tenant, 'manager', $branch, $branch);
    foreach (CashRegisterSession::query()->where('branch_id', $branch->id)->where('status', 'open')->get() as $open) {
        app(CashActions::class)->closeRegister($open, $open->expectedCashMinor(), $seedManager);
    }
    $cashier = caActAs($tenant, 'cashier', $branch, $branch);

    $component = Livewire::test(CashPanel::class)
        ->set('openingFloat', '500')
        ->call('openRegister')
        ->assertSee('Register opened')
        ->assertDontSee('Z-report');

    $session = CashRegisterSession::query()->where('status', 'open')->latest('id')->firstOrFail();

    expect(fn () => $component->instance()->recordMovement())->toThrow(HttpException::class);
    expect(fn () => $component->instance()->closeRegister())->toThrow(HttpException::class);
    expect(fn () => app(CashActions::class)->recordMovement($session, 'out', 1000, 'x', $cashier))->toThrow(AuthorizationException::class);
    expect(fn () => app(CashActions::class)->closeRegister($session, 50000, $cashier))->toThrow(AuthorizationException::class);
    expect(fn () => app(CashActions::class)->zReport($branch->id, now()->toDateString(), $cashier))->toThrow(AuthorizationException::class);

    $component->set('countedCash', '500')->call('recordCount')->assertSee('Count recorded');
    $fresh = $session->fresh();
    expect($fresh->status)->toBe('open')
        ->and($fresh->counted_cash_minor)->toBe(50000)
        ->and($fresh->counted_by)->toBe($cashier->id)
        ->and(CashMovement::query()->where('cash_register_session_id', $session->id)->count())->toBe(0);
});

test('manager can record movements, close with variance and view the z-report', function () {
    [$tenant, $branch] = caWorld();
    $manager = caActAs($tenant, 'manager', $branch, $branch);
    $session = app(CashActions::class)->openRegister(caRegister($branch), 50000, $manager);

    app(CashActions::class)->recordMovement($session, 'out', 2000, 'Supplies', $manager);
    $closed = app(CashActions::class)->closeRegister($session, 47900, $manager);

    expect($closed->status)->toBe('closed')
        ->and($closed->expected_cash_minor)->toBe(48000)
        ->and($closed->variance_minor)->toBe(-100);

    $report = app(CashActions::class)->zReport($branch->id, $closed->business_date->toDateString(), $manager);
    expect($report['cash_sessions'])->not->toBeEmpty();
});

test('accountant can view the z-report but cannot operate the register', function () {
    [$tenant, $branch] = caWorld();
    $accountant = caActAs($tenant, 'accountant', null, $branch);

    $report = app(CashActions::class)->zReport($branch->id, now()->toDateString(), $accountant);
    expect($report['branch_id'])->toBe($branch->id);

    expect(fn () => app(CashActions::class)->openRegister(caRegister($branch), 1000, $accountant))->toThrow(AuthorizationException::class);
    expect(fn () => Livewire::test(CashPanel::class)->instance()->openRegister())->toThrow(HttpException::class);
});

test('branch-assigned manager cannot operate another branch register', function () {
    [$tenant, $branch, $otherBranch] = caWorld();
    $foreignManager = caActAs($tenant, 'manager', $otherBranch, $otherBranch);
    $foreignSession = app(CashActions::class)->openRegister(caRegister($otherBranch), 40000, $foreignManager);
    $movementsBefore = CashMovement::query()->count();

    $manager = caActAs($tenant, 'manager', $branch, $branch);
    expect(fn () => app(CashActions::class)->recordMovement($foreignSession, 'out', 1000, 'x', $manager))->toThrow(AuthorizationException::class);
    expect(fn () => app(CashActions::class)->closeRegister($foreignSession, 40000, $manager))->toThrow(AuthorizationException::class);
    expect(fn () => app(CashActions::class)->zReport($otherBranch->id, now()->toDateString(), $manager))->toThrow(AuthorizationException::class);
    expect(fn () => app(CashActions::class)->openRegister(caRegister($otherBranch), 1000, $manager))->toThrow(AuthorizationException::class);

    $fresh = $foreignSession->fresh();
    expect($fresh->status)->toBe('open')
        ->and(CashMovement::query()->count())->toBe($movementsBefore);
});
