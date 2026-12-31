<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\CashRegister;
use App\Modules\Billing\Models\CashRegisterSession;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Models\PaymentAllocation;
use App\Modules\Billing\Models\Refund;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * P3-04a refund approval depth (plan 7 + Fixture D): cashier
 * requests, manager approval to the BDT 2,000 cumulative
 * related-refund ceiling, owner above it, payment-level and
 * allocation-level limits both enforced, settled invoices
 * never reopen.
 *
 * @return array<int, mixed>
 */
function refundApprovalWorld(): array
{
    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    $otherBranch = $tenant->branches()->create(['name' => 'Other', 'slug' => 'other', 'is_active' => true]);
    $members = [];
    foreach (['owner', 'manager', 'cashier', 'waiter'] as $role) {
        $members[$role] = TenantMembership::factory()->create([
            'tenant_id' => $tenant->id, 'role' => $role, 'status' => 'active', 'branch_id' => $branch->id,
        ]);
    }
    $members['other_manager'] = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'manager', 'status' => 'active', 'branch_id' => $otherBranch->id,
    ]);

    return [$tenant, $branch, $otherBranch, $members];
}

function refundApprovalInvoice($tenant, $branch, int $totalMinor, int $invoiceNo): Invoice
{
    return Invoice::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'business_date' => now('Asia/Dhaka')->toDateString(),
        'invoice_no' => $invoiceNo,
        'status' => 'paid',
        'subtotal_minor' => $totalMinor,
        'total_minor' => $totalMinor,
        'paid_minor_cache' => $totalMinor,
        'balance_minor_cache' => 0,
        'issued_at' => now(),
        'tenant_name_snapshot' => $tenant->name,
        'branch_name_snapshot' => $branch->name,
    ]);
}

/**
 * One captured bkash payment allocated across the given
 * invoices: [invoice, allocatedMinor] pairs.
 */
function refundApprovalPayment($tenant, $branch, int $amountMinor, array $allocations): Payment
{
    $payment = Payment::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'method' => 'bkash',
        'amount_minor' => $amountMinor,
        'status' => 'captured',
        'received_at' => now(),
        'business_date' => now('Asia/Dhaka')->toDateString(),
        'idempotency_key' => 'refund-approval-pay:'.Str::uuid(),
    ]);
    foreach ($allocations as [$invoice, $allocatedMinor]) {
        PaymentAllocation::create([
            'tenant_id' => $tenant->id,
            'payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'amount_minor' => $allocatedMinor,
            'allocated_at' => now(),
            'idempotency_key' => 'refund-approval-alloc:'.Str::uuid(),
        ]);
    }

    return $payment;
}

test('fixture D: payment and allocation refund limits both hold and settled invoices stay settled', function () {
    [$tenant, $branch, , $members] = refundApprovalWorld();
    $invoiceA = refundApprovalInvoice($tenant, $branch, 60_000, 1);
    $invoiceB = refundApprovalInvoice($tenant, $branch, 40_000, 2);
    // Payment ৳1,000 allocated A ৳600 / B ৳400.
    $payment = refundApprovalPayment($tenant, $branch, 100_000, [[$invoiceA, 60_000], [$invoiceB, 40_000]]);
    $billing = app(BillingActions::class);

    $refund1 = $billing->requestRefund($members['cashier'], $payment, $invoiceA, 50_000, 'guest_complaint', 'fixture-d-1');
    expect($refund1->requested_by_membership_id)->toBe($members['cashier']->id)
        ->and($refund1->status)->toBe('requested');

    // Allocation-level: 500 + 200 > 600 although the payment
    // still has headroom.
    expect(fn () => $billing->requestRefund($members['cashier'], $payment, $invoiceA, 20_000, 'guest_complaint', 'fixture-d-2'))
        ->toThrow(ValidationException::class);

    $refund3 = $billing->requestRefund($members['cashier'], $payment, $invoiceB, 40_000, 'guest_complaint', 'fixture-d-3');

    // B allocation exhausted (and payment cumulative 900 + 150
    // would exceed 1,000 too).
    expect(fn () => $billing->requestRefund($members['cashier'], $payment, $invoiceB, 15_000, 'guest_complaint', 'fixture-d-4'))
        ->toThrow(ValidationException::class);

    foreach ([$refund1, $refund3] as $refund) {
        $billing->payRefund($members['manager'], $billing->approveRefund($refund, $members['manager']));
    }

    // Net collections ৳100, outstanding ৳0, balances never reopen.
    expect($invoiceA->fresh()->status)->toBe('partially_refunded')
        ->and($invoiceA->fresh()->paid_minor_cache)->toBe(10_000)
        ->and($invoiceA->fresh()->balance_minor_cache)->toBe(0)
        ->and($invoiceB->fresh()->status)->toBe('refunded')
        ->and($invoiceB->fresh()->paid_minor_cache)->toBe(0)
        ->and($invoiceB->fresh()->balance_minor_cache)->toBe(0)
        ->and((int) Refund::query()->where('status', 'paid')->sum('amount_minor'))->toBe(90_000);
});

test('manager approval ceiling is cumulative across related refunds and owner approves above it', function () {
    [$tenant, $branch, , $members] = refundApprovalWorld();
    $invoice = refundApprovalInvoice($tenant, $branch, 300_000, 1);
    $payment = refundApprovalPayment($tenant, $branch, 300_000, [[$invoice, 300_000]]);
    $billing = app(BillingActions::class);

    // Splitting cannot bypass: ৳1,500 approved by the manager,
    // the next related ৳600 would take the cumulative total to
    // ৳2,100, above the BDT 2,000 ceiling.
    $first = $billing->requestRefund($members['cashier'], $payment, $invoice, 150_000, 'quality', 'ceiling-1');
    $second = $billing->requestRefund($members['cashier'], $payment, $invoice, 60_000, 'quality', 'ceiling-2');
    $billing->approveRefund($first, $members['manager']);
    expect($first->fresh()->approved_at)->not->toBeNull()
        ->and(fn () => $billing->approveRefund($second, $members['manager']))
        ->toThrow(AuthorizationException::class)
        ->and($second->fresh()->status)->toBe('requested');

    $billing->approveRefund($second, $members['owner']);
    expect($second->fresh()->status)->toBe('approved')
        ->and($second->fresh()->approved_by_membership_id)->toBe($members['owner']->id);

    // The ceiling is a tenant setting: raising it lets the
    // manager approve a further related refund.
    app(TenantSettings::class)->set('billing.refund_manager_ceiling_minor', 300_000);
    $third = $billing->requestRefund($members['cashier'], $payment, $invoice, 90_000, 'quality', 'ceiling-3');
    $billing->approveRefund($third, $members['manager']);
    expect($third->fresh()->status)->toBe('approved');
});

test('refund request and approval are permission and branch checked and rejection frees the reservation', function () {
    [$tenant, $branch, , $members] = refundApprovalWorld();
    $invoice = refundApprovalInvoice($tenant, $branch, 50_000, 1);
    $payment = refundApprovalPayment($tenant, $branch, 50_000, [[$invoice, 50_000]]);
    $billing = app(BillingActions::class);

    // Waiters cannot request; cashiers can request but never approve.
    expect(fn () => $billing->requestRefund($members['waiter'], $payment, $invoice, 50_000, 'quality', 'perm-1'))
        ->toThrow(AuthorizationException::class);
    $refund = $billing->requestRefund($members['cashier'], $payment, $invoice, 50_000, 'quality', 'perm-2');
    expect(fn () => $billing->approveRefund($refund, $members['cashier']))
        ->toThrow(AuthorizationException::class)
        // A manager pinned to another branch cannot approve here.
        ->and(fn () => $billing->approveRefund($refund, $members['other_manager']))
        ->toThrow(AuthorizationException::class)
        ->and($refund->fresh()->status)->toBe('requested');

    // Rejection is terminal and frees the reserved amount so a
    // fresh request for the whole allocation succeeds.
    $billing->rejectRefund($refund, $members['manager'], 'No fault found');
    expect($refund->fresh()->status)->toBe('rejected')
        ->and($refund->fresh()->rejected_by_membership_id)->toBe($members['manager']->id)
        ->and($refund->fresh()->rejection_reason)->toBe('No fault found')
        ->and(fn () => $billing->approveRefund($refund->fresh(), $members['manager']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $billing->payRefund($members['manager'], $refund->fresh()))
        ->toThrow(ValidationException::class);

    $retry = $billing->requestRefund($members['cashier'], $payment, $invoice, 50_000, 'quality', 'perm-3');
    expect($retry->status)->toBe('requested');
});

test('refund request idempotency replays the same payload and conflicts on a different one', function () {
    [$tenant, $branch, , $members] = refundApprovalWorld();
    $invoice = refundApprovalInvoice($tenant, $branch, 50_000, 1);
    $payment = refundApprovalPayment($tenant, $branch, 50_000, [[$invoice, 50_000]]);
    $billing = app(BillingActions::class);

    $first = $billing->requestRefund($members['cashier'], $payment, $invoice, 20_000, 'quality', 'idem-1');
    $replay = $billing->requestRefund($members['manager'], $payment, $invoice, 20_000, 'quality', 'idem-1');
    expect($replay->id)->toBe($first->id)
        ->and(Refund::query()->count())->toBe(1)
        // Same key, different amount: conflict, nothing changes.
        ->and(fn () => $billing->requestRefund($members['cashier'], $payment, $invoice, 21_000, 'quality', 'idem-1'))
        ->toThrow(ValidationException::class)
        // An unauthorised actor cannot replay the key to read it back.
        ->and(fn () => $billing->requestRefund($members['waiter'], $payment, $invoice, 20_000, 'quality', 'idem-1'))
        ->toThrow(AuthorizationException::class)
        ->and(Refund::query()->count())->toBe(1);
});

test('payment-level limit holds independently and approval and payment revalidate legacy over-cap refunds', function () {
    [$tenant, $branch, , $members] = refundApprovalWorld();
    $invoiceA = refundApprovalInvoice($tenant, $branch, 80_000, 1);
    $invoiceB = refundApprovalInvoice($tenant, $branch, 80_000, 2);
    // Corrupt/legacy allocations exceed the captured payment:
    // allocation headroom alone must not authorise over-refund.
    $payment = refundApprovalPayment($tenant, $branch, 100_000, [[$invoiceA, 80_000], [$invoiceB, 80_000]]);
    $billing = app(BillingActions::class);

    $billing->requestRefund($members['cashier'], $payment, $invoiceA, 80_000, 'quality', 'cap-1');
    expect(fn () => $billing->requestRefund($members['cashier'], $payment, $invoiceB, 30_000, 'quality', 'cap-2'))
        ->toThrow(ValidationException::class);

    // A legacy/direct requested refund beyond the allocation
    // cannot be approved, and a direct approved one cannot be paid.
    $legacy = Refund::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'payment_id' => $payment->id, 'invoice_id' => $invoiceB->id,
        'amount_minor' => 90_000, 'reason_code' => 'legacy', 'status' => 'requested',
        'idempotency_key' => 'cap-legacy-1',
        'original_payment_amount_snapshot' => 100_000,
        'original_invoice_total_snapshot' => 80_000,
    ]);
    expect(fn () => $billing->approveRefund($legacy, $members['owner']))
        ->toThrow(ValidationException::class)
        ->and($legacy->fresh()->status)->toBe('requested');

    $legacy->forceFill(['status' => 'approved', 'approved_by_membership_id' => $members['owner']->id])->save();
    expect(fn () => $billing->payRefund($members['owner'], $legacy->fresh()))
        ->toThrow(ValidationException::class)
        ->and($legacy->fresh()->status)->toBe('approved')
        ->and($invoiceB->fresh()->paid_minor_cache)->toBe(80_000);
});

/**
 * Genuine PostgreSQL races: a lock-holder holds the payment
 * row while both workers start, and each worker must prove
 * pg_blocking_pids contention before release, so neither race
 * can pass as sequential execution.
 */
function refundRaceChild(string $dir, string $name, callable $fn): int
{
    $pid = pcntl_fork();
    if ($pid === 0) {
        try {
            DB::purge();
            DB::reconnect();
            file_put_contents("{$dir}/{$name}.pid", (string) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
            refundRaceWaitFile("{$dir}/{$name}.go");
            $result = $fn();
            $result = is_string($result) && $result !== '' ? $result : 'done';
        } catch (Throwable $e) {
            $result = 'error:'.$e->getMessage();
        }
        file_put_contents("{$dir}/{$name}.txt", $result);
        posix_kill(posix_getpid(), SIGKILL);
    }

    return $pid;
}

function refundRaceWaitFile(string $path, int $timeoutSeconds = 30): bool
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

function refundRaceWaitBlocked(string $dir, string $name, int $timeoutSeconds = 10): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    while (microtime(true) < $deadline) {
        $backendPid = @file_get_contents("{$dir}/{$name}.pid");
        if ($backendPid !== false && $backendPid !== '') {
            $row = DB::selectOne('SELECT cardinality(pg_blocking_pids(?)) AS blockers', [(int) $backendPid]);
            if ((int) $row->blockers > 0) {
                return true;
            }
        }
        if (file_exists("{$dir}/{$name}.txt")) {
            return false;
        }
        usleep(50_000);
    }

    return false;
}

/**
 * Fork two workers against one payment row held by a
 * lock-holder. Returns [result strings, blocked flags].
 *
 * @param  array<int, callable(): ?string>  $workers
 * @return array{list<string>, list<bool>}
 */
function refundRaceRun(int $paymentId, array $workers): array
{
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-refund-race-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = refundRaceChild($dir, 'holder', function () use ($dir, $paymentId) {
        DB::beginTransaction();
        DB::table('payments')->where('id', $paymentId)->lockForUpdate()->first();
        file_put_contents("{$dir}/locked", '1');
        refundRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $pids = [];
    foreach ($workers as $i => $worker) {
        $pids[$i] = refundRaceChild($dir, "worker{$i}", $worker);
    }
    DB::reconnect();
    touch("{$dir}/holder.go");
    refundRaceWaitFile("{$dir}/locked");
    $blocked = [];
    foreach ($workers as $i => $worker) {
        touch("{$dir}/worker{$i}.go");
        $blocked[] = refundRaceWaitBlocked($dir, "worker{$i}");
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

function refundRaceContext(int $tenantId): void
{
    app(TenantContext::class)->set(Tenant::query()->findOrFail($tenantId));
}

afterEach(function () {
    $tenantId = $GLOBALS['refund_race_tenant_id'] ?? null;
    if (! $tenantId) {
        return;
    }
    DB::commit();
    foreach (['domain_event_outbox', 'refunds', 'payment_allocations', 'payments', 'invoices', 'cash_register_sessions', 'cash_registers', 'tenant_memberships', 'tenant_settings', 'branches'] as $table) {
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
            DB::table($table)->where('tenant_id', $tenantId)->delete();
        }
    }
    DB::table('tenants')->where('id', $tenantId)->delete();
    $GLOBALS['refund_race_tenant_id'] = null;
    DB::beginTransaction();
});

test('competing refund requests never exceed the payment cap and same-key retries create one refund', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
    [$tenant, $branch, , $members] = refundApprovalWorld();
    $GLOBALS['refund_race_tenant_id'] = $tenant->id;
    $invoice = refundApprovalInvoice($tenant, $branch, 100_000, 1);
    $payment = refundApprovalPayment($tenant, $branch, 100_000, [[$invoice, 100_000]]);
    $cashierId = $members['cashier']->id;

    // Two ৳800 requests against a ৳1,000 payment: exactly one
    // reserves, the other is rejected on the locked figures.
    [$results, $blocked] = refundRaceRun($payment->id, [
        fn () => refundRaceRequest($tenant->id, $cashierId, $payment->id, $invoice->id, 80_000, 'race-cap-a'),
        fn () => refundRaceRequest($tenant->id, $cashierId, $payment->id, $invoice->id, 80_000, 'race-cap-b'),
    ]);
    sort($results);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toStartWith('error:')
        ->and(Refund::withoutTenantScope()->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and((int) Refund::withoutTenantScope()->where('tenant_id', $tenant->id)->sum('amount_minor'))->toBe(80_000);

    // Same key + same payload concurrently: both return the
    // one original refund.
    [$results, $blocked] = refundRaceRun($payment->id, [
        fn () => refundRaceRequest($tenant->id, $cashierId, $payment->id, $invoice->id, 20_000, 'race-idem'),
        fn () => refundRaceRequest($tenant->id, $cashierId, $payment->id, $invoice->id, 20_000, 'race-idem'),
    ]);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toBe($results[0])
        ->and(Refund::withoutTenantScope()->where('tenant_id', $tenant->id)->where('idempotency_key', 'race-idem')->count())->toBe(1);
});

function refundRaceRequest(int $tenantId, int $cashierId, int $paymentId, int $invoiceId, int $amountMinor, string $key): string
{
    refundRaceContext($tenantId);
    $refund = app(BillingActions::class)->requestRefund(
        TenantMembership::withoutTenantScope()->findOrFail($cashierId),
        Payment::withoutTenantScope()->findOrFail($paymentId),
        Invoice::withoutTenantScope()->findOrFail($invoiceId),
        $amountMinor,
        'quality',
        $key,
    );

    return 'done:'.$refund->id;
}

test('concurrent manager approvals cannot split past the cumulative ceiling', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
    [$tenant, $branch, , $members] = refundApprovalWorld();
    $GLOBALS['refund_race_tenant_id'] = $tenant->id;
    $invoice = refundApprovalInvoice($tenant, $branch, 300_000, 1);
    $payment = refundApprovalPayment($tenant, $branch, 300_000, [[$invoice, 300_000]]);
    $billing = app(BillingActions::class);
    $first = $billing->requestRefund($members['cashier'], $payment, $invoice, 150_000, 'quality', 'race-ceiling-a');
    $second = $billing->requestRefund($members['cashier'], $payment, $invoice, 150_000, 'quality', 'race-ceiling-b');
    $managerId = $members['manager']->id;

    // Each approval alone is under BDT 2,000; together they
    // are ৳3,000, so exactly one manager approval lands.
    [$results, $blocked] = refundRaceRun($payment->id, [
        fn () => refundRaceApprove($tenant->id, $managerId, $first->id),
        fn () => refundRaceApprove($tenant->id, $managerId, $second->id),
    ]);
    sort($results);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toBe('done')
        ->and($results[1])->toStartWith('error:')
        ->and(Refund::withoutTenantScope()->where('tenant_id', $tenant->id)->where('status', 'approved')->count())->toBe(1)
        ->and(Refund::withoutTenantScope()->where('tenant_id', $tenant->id)->where('status', 'requested')->count())->toBe(1);

    // The owner can approve the remainder.
    $remaining = Refund::withoutTenantScope()->where('tenant_id', $tenant->id)->where('status', 'requested')->firstOrFail();
    $billing->approveRefund($remaining, $members['owner']);
    expect($remaining->fresh()->status)->toBe('approved');
});

function refundRaceApprove(int $tenantId, int $managerId, int $refundId): string
{
    refundRaceContext($tenantId);
    app(BillingActions::class)->approveRefund(
        Refund::withoutTenantScope()->findOrFail($refundId),
        TenantMembership::withoutTenantScope()->findOrFail($managerId),
    );

    return 'done';
}

test('migration 000038 rollback refuses while refund approval evidence exists', function () {
    [$tenant, $branch, , $members] = refundApprovalWorld();
    $invoice = refundApprovalInvoice($tenant, $branch, 50_000, 1);
    $payment = refundApprovalPayment($tenant, $branch, 50_000, [[$invoice, 50_000]]);
    $refund = app(BillingActions::class)->requestRefund($members['cashier'], $payment, $invoice, 10_000, 'quality', 'rollback-1');
    $migration = require database_path('migrations/2026_12_31_000038_refund_approval_depth.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and(Schema::hasColumn('refunds', 'requested_by_membership_id'))->toBeTrue();

    $refund->delete();
    $migration->down();
    expect(Schema::hasColumn('refunds', 'requested_by_membership_id'))->toBeFalse();
    $migration->up();
    expect(Schema::hasColumn('refunds', 'requested_by_membership_id'))->toBeTrue();
});

test('refund payment requires an authorised fresh actor for the refund tenant and branch', function () {
    [$tenant, $branch, , $members] = refundApprovalWorld();
    $invoice = refundApprovalInvoice($tenant, $branch, 50_000, 1);
    $payment = refundApprovalPayment($tenant, $branch, 50_000, [[$invoice, 50_000]]);
    $payment->forceFill(['method' => 'cash'])->save();
    $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Counter']);
    $cashSession = CashRegisterSession::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'cash_register_id' => $register->id,
        'business_date' => now('Asia/Dhaka')->toDateString(), 'opened_at' => now(),
        'opening_float_minor' => 100_000, 'status' => 'open',
    ]);
    $billing = app(BillingActions::class);
    $refund = $billing->requestRefund($members['cashier'], $payment, $invoice, 50_000, 'quality', 'pay-auth-1');
    $billing->approveRefund($refund, $members['manager']);

    $otherTenant = Tenant::factory()->create();
    $otherTenantManager = TenantMembership::factory()->create([
        'tenant_id' => $otherTenant->id, 'role' => 'manager', 'status' => 'active', 'branch_id' => null,
    ]);
    $staleCashier = $members['cashier']->fresh();
    $members['cashier']->forceFill(['status' => 'suspended'])->save();

    foreach ([$members['waiter'], $members['other_manager'], $otherTenantManager, $staleCashier] as $actor) {
        expect(fn () => $billing->payRefund($actor, $refund->fresh()))
            ->toThrow(AuthorizationException::class);
    }
    expect($refund->fresh()->status)->toBe('approved')
        ->and($refund->fresh()->paid_at)->toBeNull();

    // A mismatched ambient tenant context fails closed instead
    // of letting tenant-scoped cache/loyalty reads run against
    // the wrong tenant. In the refund's own context, a cashier
    // may execute an already-approved refund.
    $members['cashier']->forceFill(['status' => 'active'])->save();
    app(TenantContext::class)->set($otherTenant);
    expect(fn () => $billing->payRefund($members['cashier'], $refund->fresh()))
        ->toThrow(AuthorizationException::class);
    app(TenantContext::class)->set($tenant);
    $paid = $billing->payRefund($members['cashier'], $refund->fresh());
    expect($paid->status)->toBe('paid')
        ->and($paid->paid_by_membership_id)->toBe($members['cashier']->id)
        ->and($paid->cash_register_session_id)->toBe($cashSession->id)
        ->and($invoice->fresh()->paid_minor_cache)->toBe(0);
});

test('approver attribution survives membership deletion and blocks unsafe migration rollback', function () {
    [$tenant, $branch, , $members] = refundApprovalWorld();
    $invoice = refundApprovalInvoice($tenant, $branch, 50_000, 1);
    $payment = refundApprovalPayment($tenant, $branch, 50_000, [[$invoice, 50_000]]);
    $billing = app(BillingActions::class);
    $refund = $billing->requestRefund($members['cashier'], $payment, $invoice, 10_000, 'quality', 'approver-history-1');
    $billing->approveRefund($refund, $members['manager']);
    $approverId = $members['manager']->id;

    $members['manager']->delete();
    expect($refund->fresh()->approved_by_membership_id)->toBe($approverId);

    // A legacy-shaped row whose only evidence is an orphaned
    // approver id must not roll back into an FK that would fail
    // or rewrite the attribution to null.
    $refund->delete();
    $legacy = Refund::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
        'payment_id' => $payment->id, 'invoice_id' => $invoice->id,
        'amount_minor' => 10_000, 'reason_code' => 'legacy', 'status' => 'approved',
        'approved_by_membership_id' => $approverId,
        'idempotency_key' => 'approver-history-legacy',
        'original_payment_amount_snapshot' => 50_000,
        'original_invoice_total_snapshot' => 50_000,
    ]);
    $migration = require database_path('migrations/2026_12_31_000038_refund_approval_depth.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and(Schema::hasColumn('refunds', 'requested_by_membership_id'))->toBeTrue()
        ->and($legacy->fresh()->approved_by_membership_id)->toBe($approverId);

    $legacy->delete();
    $migration->down();
    expect(Schema::hasColumn('refunds', 'requested_by_membership_id'))->toBeFalse();
    $migration->up();
    expect(Schema::hasColumn('refunds', 'requested_by_membership_id'))->toBeTrue();
});

test('duplicate approval racing refund payment serialises without deadlock', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
    [$tenant, $branch, , $members] = refundApprovalWorld();
    $GLOBALS['refund_race_tenant_id'] = $tenant->id;
    $invoice = refundApprovalInvoice($tenant, $branch, 50_000, 1);
    $payment = refundApprovalPayment($tenant, $branch, 50_000, [[$invoice, 50_000]]);
    $payment->forceFill(['method' => 'cash'])->save();
    $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Counter']);
    CashRegisterSession::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'cash_register_id' => $register->id,
        'business_date' => now('Asia/Dhaka')->toDateString(), 'opened_at' => now(),
        'opening_float_minor' => 100_000, 'status' => 'open',
    ]);
    $billing = app(BillingActions::class);
    $refund = $billing->requestRefund($members['cashier'], $payment, $invoice, 50_000, 'quality', 'race-approve-pay');
    $billing->approveRefund($refund, $members['manager']);
    $managerId = $members['manager']->id;
    $cashierId = $members['cashier']->id;

    // Canonical order is cash session -> payment -> invoice ->
    // refund. The payment-row holder proves both workers contend
    // before release; neither may surface a deadlock.
    [$results, $blocked] = refundRaceRun($payment->id, [
        fn () => refundRaceApprove($tenant->id, $managerId, $refund->id),
        fn () => refundRacePay($tenant->id, $cashierId, $refund->id),
    ]);
    sort($results);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toBe('done')
        ->and($results[1])->toStartWith('error:')
        ->and($results[1])->not->toContain('deadlock')
        ->and($refund->fresh()->status)->toBe('paid')
        ->and($refund->fresh()->paid_by_membership_id)->toBe($cashierId);
});

function refundRacePay(int $tenantId, int $cashierId, int $refundId): string
{
    refundRaceContext($tenantId);
    app(BillingActions::class)->payRefund(
        TenantMembership::withoutTenantScope()->findOrFail($cashierId),
        Refund::withoutTenantScope()->findOrFail($refundId),
    );

    return 'done';
}
