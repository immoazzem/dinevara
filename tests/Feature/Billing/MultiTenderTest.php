<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Actions\CashActions;
use App\Modules\Billing\Models\CashRegister;
use App\Modules\Billing\Models\CashRegisterSession;
use App\Modules\Billing\Models\CreditLedgerEntry;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\MultiTenderSettlement;
use App\Modules\Billing\Models\Payment;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Ordering\Models\Order;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @return array<int, mixed> */
function mtWorld(): array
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
    $customer = Customer::create([
        'tenant_id' => $tenant->id, 'name' => 'Multi Guest',
        'phone' => '017'.random_int(10000000, 99999999), 'status' => 'active',
    ]);
    $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Counter']);
    app(CashActions::class)->openRegister($register, 100_000, $members['cashier']);

    return [$tenant, $branch, $members, $customer];
}

function mtInvoice($tenant, $branch, ?Customer $customer, int $totalMinor, int $invoiceNo): Invoice
{
    return Invoice::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'loyalty_customer_id' => $customer?->id,
        'business_date' => now('Asia/Dhaka')->toDateString(),
        'invoice_no' => $invoiceNo,
        'status' => 'issued',
        'subtotal_minor' => $totalMinor,
        'total_minor' => $totalMinor,
        'paid_minor_cache' => 0,
        'balance_minor_cache' => $totalMinor,
        'issued_at' => now(),
        'tenant_name_snapshot' => $tenant->name,
        'branch_name_snapshot' => $branch->name,
    ]);
}

test('multi-tender settlement splits cash bkash and credit atomically with per-tender change', function () {
    [$tenant, $branch, $members, $customer] = mtWorld();
    $billing = app(BillingActions::class);
    $invoice = mtInvoice($tenant, $branch, $customer, 100_000, 1);
    $billing->grantCustomerCredit($members['manager'], $branch, $customer, 20_000, 'credit_note', 'mt-grant');

    // Waiter cannot charge; other-branch manager cannot charge here.
    $tenders = [
        ['method' => 'cash', 'amount_minor' => 50_000, 'tendered_minor' => 60_000],
        ['method' => 'bkash', 'amount_minor' => 30_000, 'reference' => 'BK123'],
        ['method' => 'credit', 'amount_minor' => 20_000],
    ];
    expect(fn () => $billing->settleInvoiceMultiTender($members['waiter'], $invoice, $tenders, 'mt-1'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $billing->settleInvoiceMultiTender($members['other_manager'], $invoice, $tenders, 'mt-1'))
        ->toThrow(AuthorizationException::class)
        // Cashier may charge cash/bkash but credit needs credits.manage.
        ->and(fn () => $billing->settleInvoiceMultiTender($members['cashier'], $invoice, $tenders, 'mt-1'))
        ->toThrow(AuthorizationException::class)
        ->and(Payment::query()->count())->toBe(0)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(100_000);

    $result = $billing->settleInvoiceMultiTender($members['manager'], $invoice, $tenders, 'mt-1');

    expect($result['applied_minor'])->toBe(100_000)
        ->and($result['change_minor'])->toBe(10_000)
        ->and($result['balance_minor'])->toBe(0)
        ->and(count($result['payments']))->toBe(2)
        ->and(count($result['credit_entries']))->toBe(1)
        ->and($invoice->fresh()->status)->toBe('paid')
        // Paid cache is collected cash only: cash 500 + bkash 300.
        ->and($invoice->fresh()->paid_minor_cache)->toBe(80_000)
        ->and($invoice->fresh()->netCreditAppliedMinor())->toBe(20_000)
        ->and($billing->customerCreditBalance($members['manager'], $customer))->toBe(0)
        // Loyalty earns on collected ৳800 at 1pt/৳100, never on credit.
        ->and($customer->fresh()->loyalty_points_cache)->toBe(8);

    $cash = collect($result['payments'])->firstWhere('method', 'cash');
    $bkash = collect($result['payments'])->firstWhere('method', 'bkash');
    expect($cash->tendered_minor)->toBe(60_000)
        ->and($cash->change_minor)->toBe(10_000)
        ->and($cash->cashKeptMinor())->toBe(50_000)
        ->and($bkash->tendered_minor)->toBeNull()
        ->and($bkash->change_minor)->toBeNull()
        ->and($bkash->reference)->toBe('BK123');

    // Replay: same key + same payload returns the same rows, no doubles.
    $replay = $billing->settleInvoiceMultiTender($members['manager'], $invoice, $tenders, 'mt-1');
    expect(collect($replay['payments'])->pluck('id')->all())
        ->toBe(collect($result['payments'])->pluck('id')->all())
        ->and($replay['credit_entries'][0]->id)->toBe($result['credit_entries'][0]->id)
        ->and(Payment::query()->count())->toBe(2)
        // Same key, different payload: conflict, nothing changes.
        ->and(fn () => $billing->settleInvoiceMultiTender($members['manager'], $invoice, [
            ['method' => 'cash', 'amount_minor' => 100_000, 'tendered_minor' => 100_000],
        ], 'mt-1'))->toThrow(ValidationException::class)
        ->and(Payment::query()->count())->toBe(2);
});

test('multi-tender per-tender change rules and atomic failure leave nothing behind', function () {
    [$tenant, $branch, $members, $customer] = mtWorld();
    $billing = app(BillingActions::class);
    $invoice = mtInvoice($tenant, $branch, $customer, 50_000, 1);

    // Non-cash over-tender (change) is refused; non-cash needs a reference;
    // cash tendered below amount is refused; sum above balance is refused.
    foreach ([
        [['method' => 'bkash', 'amount_minor' => 50_000, 'tendered_minor' => 60_000, 'reference' => 'X1']],
        [['method' => 'bkash', 'amount_minor' => 50_000]],
        [['method' => 'card', 'amount_minor' => 50_000, 'reference' => '']],
        [['method' => 'cash', 'amount_minor' => 50_000, 'tendered_minor' => 40_000]],
        [['method' => 'cash', 'amount_minor' => 30_000], ['method' => 'bkash', 'amount_minor' => 30_000, 'reference' => 'X2']],
        [['method' => 'cash', 'amount_minor' => 0]],
        [['method' => 'cheque', 'amount_minor' => 50_000]],
        [],
    ] as $i => $bad) {
        expect(fn () => $billing->settleInvoiceMultiTender($members['cashier'], $invoice, $bad, 'mt-bad-'.$i))
            ->toThrow(ValidationException::class);
    }
    expect(Payment::query()->count())->toBe(0)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(50_000);

    // Atomicity: credit tender exceeds the credit balance, so the
    // earlier cash tender must roll back too.
    $billing->grantCustomerCredit($members['manager'], $branch, $customer, 10_000, 'credit_note', 'mt-grant-2');
    expect(fn () => $billing->settleInvoiceMultiTender($members['manager'], $invoice, [
        ['method' => 'cash', 'amount_minor' => 30_000, 'tendered_minor' => 30_000],
        ['method' => 'credit', 'amount_minor' => 20_000],
    ], 'mt-atomic'))->toThrow(ValidationException::class)
        ->and(Payment::query()->count())->toBe(0)
        ->and(CreditLedgerEntry::query()->where('entry_type', 'credit_applied')->count())->toBe(0)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(50_000)
        ->and($billing->customerCreditBalance($members['manager'], $customer))->toBe(10_000);

    // Partial multi-tender is allowed and leaves the rest outstanding.
    $result = $billing->settleInvoiceMultiTender($members['cashier'], $invoice, [
        ['method' => 'cash', 'amount_minor' => 20_000, 'tendered_minor' => 50_000],
        ['method' => 'nagad', 'amount_minor' => 10_000, 'reference' => 'NG9'],
    ], 'mt-partial');
    expect($result['applied_minor'])->toBe(30_000)
        ->and($result['change_minor'])->toBe(30_000)
        ->and($result['balance_minor'])->toBe(20_000)
        ->and($invoice->fresh()->status)->toBe('partially_paid')
        ->and($invoice->fresh()->paid_minor_cache)->toBe(30_000);
});

/** Fork helpers mirroring the credit race proof. */
function mtRaceChild(string $dir, string $name, callable $fn): int
{
    $pid = pcntl_fork();
    if ($pid === 0) {
        try {
            DB::purge();
            DB::reconnect();
            file_put_contents("{$dir}/{$name}.pid", (string) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
            mtRaceWaitFile("{$dir}/{$name}.go");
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

function mtRaceWaitFile(string $path, int $timeoutSeconds = 30): bool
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
 * @param  array<int, callable(): ?string>  $workers
 * @return array{list<string>, list<bool>}
 */
function mtRaceRun(string $table, int $rowId, array $workers): array
{
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-mt-race-'.getmypid().'-'.Str::random(8);
    mkdir($dir, 0777, true);
    $holder = mtRaceChild($dir, 'holder', function () use ($dir, $table, $rowId) {
        DB::beginTransaction();
        DB::table($table)->where('id', $rowId)->lockForUpdate()->first();
        file_put_contents("{$dir}/locked", '1');
        mtRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $pids = [];
    foreach ($workers as $i => $worker) {
        $pids[$i] = mtRaceChild($dir, "worker{$i}", $worker);
    }
    DB::reconnect();
    touch("{$dir}/holder.go");
    mtRaceWaitFile("{$dir}/locked");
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
    $tenantId = $GLOBALS['mt_race_tenant_id'] ?? null;
    if (! $tenantId) {
        return;
    }
    DB::commit();
    if (DB::connection()->getDriverName() === 'pgsql') {
        DB::statement('ALTER TABLE credit_ledger_entries DISABLE TRIGGER credit_ledger_entries_append_only');
        DB::statement('ALTER TABLE outstanding_followups DISABLE TRIGGER outstanding_followups_append_only');
        DB::statement('ALTER TABLE multi_tender_settlements DISABLE TRIGGER multi_tender_settlements_append_only');
    }
    foreach (['multi_tender_settlements', 'domain_event_outbox', 'outstanding_followups', 'credit_ledger_entries', 'loyalty_transactions', 'payment_allocations', 'payments', 'cash_register_sessions', 'cash_registers', 'invoices', 'orders', 'customers', 'tenant_memberships', 'branches'] as $table) {
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
            DB::table($table)->where('tenant_id', $tenantId)->delete();
        }
    }
    if (DB::connection()->getDriverName() === 'pgsql') {
        DB::statement('ALTER TABLE credit_ledger_entries ENABLE TRIGGER credit_ledger_entries_append_only');
        DB::statement('ALTER TABLE outstanding_followups ENABLE TRIGGER outstanding_followups_append_only');
        DB::statement('ALTER TABLE multi_tender_settlements ENABLE TRIGGER multi_tender_settlements_append_only');
    }
    DB::table('tenants')->where('id', $tenantId)->delete();
    $GLOBALS['mt_race_tenant_id'] = null;
    DB::beginTransaction();
});

test('competing multi-tender settlements serialise and same-key retries settle once', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
    [$tenant, $branch, $members, $customer] = mtWorld();
    $GLOBALS['mt_race_tenant_id'] = $tenant->id;
    $invoice = mtInvoice($tenant, $branch, $customer, 60_000, 1);
    $cashierId = $members['cashier']->id;
    $tenders = [
        ['method' => 'cash', 'amount_minor' => 40_000, 'tendered_minor' => 40_000],
        ['method' => 'bkash', 'amount_minor' => 20_000, 'reference' => 'RACE1'],
    ];
    $settle = fn (string $key) => function () use ($tenant, $cashierId, $invoice, $tenders, $key) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        $result = app(BillingActions::class)->settleInvoiceMultiTender(
            TenantMembership::withoutTenantScope()->findOrFail($cashierId),
            Invoice::withoutTenantScope()->findOrFail($invoice->id),
            $tenders,
            $key,
        );

        return 'done:'.collect($result['payments'])->pluck('id')->implode(',');
    };

    // Two different keys racing the full balance: exactly one settles.
    [$results, $blocked] = mtRaceRun('invoices', $invoice->id, [$settle('mt-race-a'), $settle('mt-race-b')]);
    sort($results);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toStartWith('error:')
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0)
        ->and(Payment::query()->count())->toBe(2);

    // Same key racing itself on a fresh invoice: both return the
    // winner's payments, settled exactly once.
    $invoice2 = mtInvoice($tenant, $branch, $customer, 60_000, 2);
    $settle2 = fn () => function () use ($tenant, $cashierId, $invoice2, $tenders) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        $result = app(BillingActions::class)->settleInvoiceMultiTender(
            TenantMembership::withoutTenantScope()->findOrFail($cashierId),
            Invoice::withoutTenantScope()->findOrFail($invoice2->id),
            $tenders,
            'mt-race-same',
        );

        return 'done:'.collect($result['payments'])->pluck('id')->implode(',');
    };
    [$results, $blocked] = mtRaceRun('invoices', $invoice2->id, [$settle2(), $settle2()]);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toBe($results[0])
        ->and($invoice2->fresh()->balance_minor_cache)->toBe(0)
        ->and(Payment::query()->count())->toBe(4);
});

test('multi-tender identity is canonical and alias or subset replay cannot impersonate it', function () {
    [$tenant, $branch, $members, $customer] = mtWorld();
    $billing = app(BillingActions::class);
    $invoice = mtInvoice($tenant, $branch, $customer, 100_000, 1);
    $tenders = [
        ['method' => 'cash', 'amount_minor' => 50_000, 'tendered_minor' => 60_000],
        ['method' => 'bkash', 'amount_minor' => 30_000, 'reference' => 'BK-ALIAS'],
    ];
    $result = $billing->settleInvoiceMultiTender($members['cashier'], $invoice, $tenders, 'mt-identity');

    // Equivalent aliases and tender order are the same settlement:
    // method case/space, reference space and an explicit exact
    // non-cash tendered amount do not mint a second settlement.
    $replay = $billing->settleInvoiceMultiTender($members['cashier'], $invoice, [
        ['method' => ' bKash ', 'amount_minor' => 30_000, 'tendered_minor' => 30_000, 'reference' => ' BK-ALIAS '],
        ['method' => 'CASH', 'amount_minor' => 50_000, 'tendered_minor' => 60_000],
    ], 'mt-identity');
    expect(MultiTenderSettlement::query()->count())->toBe(1)
        ->and($replay['settlement_id'])->toBe($result['settlement_id'])
        ->and(fn () => MultiTenderSettlement::query()->firstOrFail()->forceFill(['applied_minor' => 1])->save())
        ->toThrow(RuntimeException::class);
    expect(collect($replay['payments'])->pluck('id')->sort()->values()->all())
        ->toBe(collect($result['payments'])->pluck('id')->sort()->values()->all())
        ->and(Payment::query()->count())->toBe(2)
        // A subset is a different settlement payload, never a
        // prefix replay of the original.
        ->and(fn () => $billing->settleInvoiceMultiTender($members['cashier'], $invoice, [
            ['method' => 'cash', 'amount_minor' => 50_000, 'tendered_minor' => 60_000],
        ], 'mt-identity'))->toThrow(ValidationException::class)
        // Cash/credit references are not silently ignored identity.
        ->and(fn () => $billing->settleInvoiceMultiTender($members['cashier'], $invoice, [
            ['method' => 'cash', 'amount_minor' => 10_000, 'reference' => 'NOT-A-TXN'],
        ], 'mt-cash-reference'))->toThrow(ValidationException::class)
        ->and(Payment::query()->count())->toBe(2)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(20_000);

    // Derived tender keys live in a reserved namespace. A direct
    // payment or credit application cannot preclaim/squat one and
    // later pose as (or block) a settlement tender.
    foreach (['internal:multi-tender:squat:tender:0', 'mt-squat:tender:0'] as $key) {
        expect(fn () => $billing->recordPayment($branch, 'cash', 10_000, [$invoice->id => 10_000], $key, $members['cashier'], 10_000))
            ->toThrow(ValidationException::class);
    }
    $billing->grantCustomerCredit($members['manager'], $branch, $customer, 10_000, 'credit_note', 'mt-alias-grant');
    expect(fn () => $billing->applyCustomerCredit($members['manager'], $customer, $invoice, 10_000, 'internal:multi-tender:squat:tender:1'))
        ->toThrow(ValidationException::class)
        ->and(Payment::query()->count())->toBe(2)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(20_000);
});

test('qr is a channel not a tender and must be recorded as its underlying method', function () {
    [$tenant, $branch, $members, $customer] = mtWorld();
    $billing = app(BillingActions::class);
    $invoice = mtInvoice($tenant, $branch, $customer, 50_000, 1);

    foreach (['qr', 'bangla_qr', 'qr_payment', 'QR'] as $i => $method) {
        expect(fn () => $billing->settleInvoiceMultiTender($members['cashier'], $invoice, [
            ['method' => $method, 'amount_minor' => 50_000, 'reference' => 'QR'.$i],
        ], 'mt-qr-'.$i))->toThrow(ValidationException::class, 'QR is a payment channel');
    }
    expect(Payment::query()->count())->toBe(0)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(50_000);
});

test('multi-tender and drawer arithmetic reject overflow instead of wrapping to float', function () {
    [$tenant, $branch, $members, $customer] = mtWorld();
    $billing = app(BillingActions::class);
    $invoice = mtInvoice($tenant, $branch, $customer, 50_000, 1);

    // Each change fits signed 64-bit, their sum does not.
    expect(fn () => $billing->settleInvoiceMultiTender($members['cashier'], $invoice, [
        ['method' => 'cash', 'amount_minor' => 1, 'tendered_minor' => PHP_INT_MAX],
        ['method' => 'cash', 'amount_minor' => 1, 'tendered_minor' => PHP_INT_MAX],
    ], 'mt-overflow-change'))->toThrow(ValidationException::class)
        // Applied sum is checked before any balance comparison.
        ->and(fn () => $billing->settleInvoiceMultiTender($members['cashier'], $invoice, [
            ['method' => 'bkash', 'amount_minor' => PHP_INT_MAX, 'reference' => 'BIG1'],
            ['method' => 'nagad', 'amount_minor' => PHP_INT_MAX, 'reference' => 'BIG2'],
        ], 'mt-overflow-applied'))->toThrow(ValidationException::class)
        ->and(Payment::query()->count())->toBe(0)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(50_000);

    // Drawer expected cash is exact checked arithmetic: an opening
    // float at the signed-64 ceiling plus one kept paisa cannot
    // close as a float/wrapped variance; the session stays open.
    $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Overflow']);
    $session = app(CashActions::class)->openRegister($register, PHP_INT_MAX, $members['cashier']);
    $billing->recordPayment($branch, 'cash', 1, [$invoice->id => 1], 'mt-overflow-drawer-pay', $members['cashier'], 1);
    expect(fn () => app(CashActions::class)->closeRegister($session, PHP_INT_MAX, $members['manager']))
        ->toThrow(ValidationException::class)
        ->and($session->fresh()->status)->toBe('open');
});

test('direct payment replay is bound to its payload', function () {
    [$tenant, $branch, $members, $customer] = mtWorld();
    $billing = app(BillingActions::class);
    $invoice = mtInvoice($tenant, $branch, $customer, 50_000, 1);
    $payment = $billing->recordPayment($branch, 'bkash', 20_000, [$invoice->id => 20_000], 'direct-identity', $members['cashier'], null, 'BK-DIRECT');

    expect($billing->recordPayment($branch, 'bkash', 20_000, [$invoice->id => 20_000], 'direct-identity', $members['cashier'], null, 'BK-DIRECT')->id)
        ->toBe($payment->id)
        ->and(fn () => $billing->recordPayment($branch, 'bkash', 30_000, [$invoice->id => 30_000], 'direct-identity', $members['cashier'], null, 'BK-DIRECT'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $billing->recordPayment($branch, 'nagad', 20_000, [$invoice->id => 20_000], 'direct-identity', $members['cashier'], null, 'BK-DIRECT'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $billing->recordPayment($branch, 'bkash', 20_000, [$invoice->id => 20_000], 'direct-identity', $members['cashier'], null, 'OTHER'))
        ->toThrow(ValidationException::class)
        ->and(Payment::query()->count())->toBe(1)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(30_000);
});

test('concurrent same-key replay survives the register closing between winner and loser', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
    [$tenant, $branch, $members, $customer] = mtWorld();
    $GLOBALS['mt_race_tenant_id'] = $tenant->id;
    $invoice = mtInvoice($tenant, $branch, $customer, 60_000, 1);
    $cashierId = $members['cashier']->id;
    $managerId = $members['manager']->id;
    $sessionId = (int) DB::table('cash_register_sessions')
        ->where('branch_id', $branch->id)->where('status', 'open')->value('id');
    $tenders = [
        ['method' => 'cash', 'amount_minor' => 40_000, 'tendered_minor' => 40_000],
        ['method' => 'bkash', 'amount_minor' => 20_000, 'reference' => 'RACE-CLOSE'],
    ];
    $settle = fn () => function () use ($tenant, $cashierId, $invoice, $tenders) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        $result = app(BillingActions::class)->settleInvoiceMultiTender(
            TenantMembership::withoutTenantScope()->findOrFail($cashierId),
            Invoice::withoutTenantScope()->findOrFail($invoice->id),
            $tenders,
            'mt-race-close',
        );

        return 'done:'.collect($result['payments'])->pluck('id')->implode(',');
    };
    $close = fn (int $sid, int $counted) => function () use ($tenant, $managerId, $sid, $counted) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        app(CashActions::class)->closeRegister(
            CashRegisterSession::withoutTenantScope()->findOrFail($sid),
            $counted,
            TenantMembership::withoutTenantScope()->findOrFail($managerId),
        );

        return 'done:closed';
    };

    // Queue order on the cash-session row: winner settlement
    // (blocked on the held invoice), register close, then the
    // same-key retry. The winner commits, the close lands, and
    // only then does the retry reach the session check — it
    // must still replay the winner, not fail "no open session".
    [$results, $blocked] = mtRaceRun('invoices', $invoice->id, [
        $settle(),
        $close($sessionId, 140_000),
        $settle(),
    ]);
    expect($blocked)->toBe([true, true, true])
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toBe('done:closed')
        ->and($results[2])->toBe($results[0])
        ->and(MultiTenderSettlement::query()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(2)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0);

    // Sibling: a direct cash payment retry queued behind the
    // close replays the winner payment the same way.
    $register = CashRegister::query()->where('branch_id', $branch->id)->firstOrFail();
    $session2 = app(CashActions::class)->openRegister($register, 100_000, $members['cashier']);
    $invoice2 = mtInvoice($tenant, $branch, $customer, 50_000, 2);
    $pay = fn () => function () use ($tenant, $branch, $cashierId, $invoice2) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        $payment = app(BillingActions::class)->recordPayment(
            $branch,
            'cash',
            50_000,
            [$invoice2->id => 50_000],
            'direct-race-close',
            TenantMembership::withoutTenantScope()->findOrFail($cashierId),
            50_000,
        );

        return 'done:'.$payment->id;
    };
    [$results, $blocked] = mtRaceRun('invoices', $invoice2->id, [
        $pay(),
        $close((int) $session2->id, 150_000),
        $pay(),
    ]);
    expect($blocked)->toBe([true, true, true])
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toBe('done:closed')
        ->and($results[2])->toBe($results[0])
        ->and(Payment::query()->count())->toBe(3)
        ->and($invoice2->fresh()->balance_minor_cache)->toBe(0);

    // A different payload under the same key, queued behind
    // the close the same way, gets the identity conflict —
    // never the cash-session error and never a second
    // settlement.
    $session3 = app(CashActions::class)->openRegister($register, 100_000, $members['cashier']);
    $invoice3 = mtInvoice($tenant, $branch, $customer, 60_000, 3);
    $settle3 = fn (array $payload) => function () use ($tenant, $cashierId, $invoice3, $payload) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        $result = app(BillingActions::class)->settleInvoiceMultiTender(
            TenantMembership::withoutTenantScope()->findOrFail($cashierId),
            Invoice::withoutTenantScope()->findOrFail($invoice3->id),
            $payload,
            'mt-race-close-conflict',
        );

        return 'done:'.collect($result['payments'])->pluck('id')->implode(',');
    };
    [$results, $blocked] = mtRaceRun('invoices', $invoice3->id, [
        $settle3($tenders),
        $close((int) $session3->id, 140_000),
        $settle3([['method' => 'cash', 'amount_minor' => 60_000, 'tendered_minor' => 60_000]]),
    ]);
    expect($blocked)->toBe([true, true, true])
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toBe('done:closed')
        ->and($results[2])->toContain('already used for a different settlement')
        ->and(MultiTenderSettlement::query()->count())->toBe(2)
        ->and(Payment::query()->count())->toBe(5)
        ->and($invoice3->fresh()->balance_minor_cache)->toBe(0);
});

test('billing identity keys cannot be squatted across payment credit settlement refund or follow-up', function () {
    [$tenant, $branch, $members, $customer] = mtWorld();
    $billing = app(BillingActions::class);
    $invoice = mtInvoice($tenant, $branch, $customer, 100_000, 1);

    // A direct payment preclaiming the settlement key must not
    // let a later settlement mint a second identity under it.
    $direct = $billing->recordPayment($branch, 'bkash', 10_000, [$invoice->id => 10_000], 'shared-identity', $members['cashier'], null, 'BK-SQUAT');
    expect(fn () => $billing->settleInvoiceMultiTender($members['cashier'], $invoice, [
        ['method' => 'cash', 'amount_minor' => 10_000, 'tendered_minor' => 10_000],
    ], 'shared-identity'))->toThrow(ValidationException::class, 'already used')
        ->and(MultiTenderSettlement::query()->count())->toBe(0)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(90_000);

    // A credit grant preclaiming the key blocks settlement too.
    $billing->grantCustomerCredit($members['manager'], $branch, $customer, 5_000, 'credit_note', 'credit-squat');
    expect(fn () => $billing->settleInvoiceMultiTender($members['cashier'], $invoice, [
        ['method' => 'cash', 'amount_minor' => 10_000, 'tendered_minor' => 10_000],
    ], 'credit-squat'))->toThrow(ValidationException::class, 'already used')
        ->and(MultiTenderSettlement::query()->count())->toBe(0);

    // Once a settlement owns the key, no sibling billing action
    // may reuse it for a different operation.
    $billing->settleInvoiceMultiTender($members['cashier'], $invoice, [
        ['method' => 'cash', 'amount_minor' => 10_000, 'tendered_minor' => 10_000],
    ], 'settlement-owned');
    expect(fn () => $billing->recordPayment($branch, 'cash', 10_000, [$invoice->id => 10_000], 'settlement-owned', $members['cashier'], 10_000))
        ->toThrow(ValidationException::class, 'already used')
        ->and(fn () => $billing->grantCustomerCredit($members['manager'], $branch, $customer, 5_000, 'credit_note', 'settlement-owned'))
        ->toThrow(ValidationException::class, 'already used')
        ->and(fn () => $billing->requestRefund($members['cashier'], $direct, $invoice, 5_000, 'customer_request', 'settlement-owned'))
        ->toThrow(ValidationException::class, 'already used')
        ->and(fn () => $billing->remindOutstanding($members['cashier'], $invoice, 'please pay', 'settlement-owned'))
        ->toThrow(ValidationException::class, 'already used')
        // Reserved internal shape is refused by every sibling,
        // not only payment/credit.
        ->and(fn () => $billing->requestRefund($members['cashier'], $direct, $invoice, 5_000, 'customer_request', 'internal:multi-tender:x:tender:0'))
        ->toThrow(ValidationException::class, 'reserved')
        ->and(fn () => $billing->remindOutstanding($members['cashier'], $invoice, 'please pay', 'internal:multi-tender:x:tender:0'))
        ->toThrow(ValidationException::class, 'reserved')
        ->and(MultiTenderSettlement::query()->count())->toBe(1)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(80_000);

    // collectCashForOrder must not return a squatted payment's
    // amount as if it collected this order: a direct payment
    // for another invoice under the collect key conflicts, and
    // a reserved derived key is refused outright.
    $order = Order::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
        'channel' => 'online', 'type' => 'delivery', 'business_date' => now('Asia/Dhaka')->toDateString(),
        'order_status' => 'placed', 'fulfilment_status' => 'pending', 'payment_status_cache' => 'unpaid',
        'idempotency_key' => 'mt-collect-order', 'placed_at' => now(),
    ]);
    $orderInvoice = mtInvoice($tenant, $branch, $customer, 30_000, 2);
    $orderInvoice->forceFill(['order_id' => $order->id])->save();
    expect(fn () => $billing->collectCashForOrder($branch, $order, $members['cashier'], 'shared-identity'))
        ->toThrow(ValidationException::class, 'already used')
        ->and(fn () => $billing->collectCashForOrder($branch, $order, $members['cashier'], 'internal:multi-tender:x:tender:0'))
        ->toThrow(ValidationException::class, 'reserved')
        ->and($orderInvoice->fresh()->balance_minor_cache)->toBe(30_000)
        // The genuine collect still works and replays exactly.
        ->and($billing->collectCashForOrder($branch, $order, $members['cashier'], 'collect-owned'))->toBe(30_000)
        ->and($billing->collectCashForOrder($branch, $order, $members['cashier'], 'collect-owned'))->toBe(30_000)
        ->and($orderInvoice->fresh()->balance_minor_cache)->toBe(0);
});

test('same-key identity serialises across a non-cash winner register close and cash loser', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
    [$tenant, $branch, $members, $customer] = mtWorld();
    $GLOBALS['mt_race_tenant_id'] = $tenant->id;
    $invoice = mtInvoice($tenant, $branch, $customer, 60_000, 1);
    $invoice2 = mtInvoice($tenant, $branch, $customer, 60_000, 2);
    $cashierId = $members['cashier']->id;
    $managerId = $members['manager']->id;
    $sessionId = (int) DB::table('cash_register_sessions')
        ->where('branch_id', $branch->id)->where('status', 'open')->value('id');

    $winner = fn () => function () use ($tenant, $cashierId, $invoice) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        $result = app(BillingActions::class)->settleInvoiceMultiTender(
            TenantMembership::withoutTenantScope()->findOrFail($cashierId),
            Invoice::withoutTenantScope()->findOrFail($invoice->id),
            [['method' => 'bkash', 'amount_minor' => 60_000, 'reference' => 'IDENTITY-RACE']],
            'identity-race',
        );

        return 'done:'.$result['settlement_id'];
    };
    $close = fn () => function () use ($tenant, $managerId, $sessionId) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        app(CashActions::class)->closeRegister(
            CashRegisterSession::withoutTenantScope()->findOrFail($sessionId),
            100_000,
            TenantMembership::withoutTenantScope()->findOrFail($managerId),
        );

        return 'done:closed';
    };
    // Same key, different payload, cash tender: a one-shot
    // identity reread on the cash error cannot see the still
    // uncommitted non-cash winner, so the loser must wait on
    // the identity itself and then conflict — never report
    // the drawer timing as the outcome.
    $loser = fn () => function () use ($tenant, $cashierId, $invoice2) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        $result = app(BillingActions::class)->settleInvoiceMultiTender(
            TenantMembership::withoutTenantScope()->findOrFail($cashierId),
            Invoice::withoutTenantScope()->findOrFail($invoice2->id),
            [['method' => 'cash', 'amount_minor' => 60_000, 'tendered_minor' => 60_000]],
            'identity-race',
        );

        return 'done:'.$result['settlement_id'];
    };
    [$results, $blocked] = mtRaceRun('invoices', $invoice->id, [$winner(), $close(), $loser()]);
    expect($blocked[0])->toBeTrue()
        ->and($blocked[2])->toBeTrue()
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toBe('done:closed')
        ->and($results[2])->toContain('already used for a different settlement')
        ->and(MultiTenderSettlement::query()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0)
        ->and($invoice2->fresh()->balance_minor_cache)->toBe(60_000);

    // Concurrent squat: a direct payment racing the settlement
    // under the same key waits on the identity and conflicts
    // instead of preclaiming it while the winner is in flight.
    $invoice3 = mtInvoice($tenant, $branch, $customer, 40_000, 3);
    $invoice4 = mtInvoice($tenant, $branch, $customer, 40_000, 4);
    $settle = fn () => function () use ($tenant, $cashierId, $invoice3) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        $result = app(BillingActions::class)->settleInvoiceMultiTender(
            TenantMembership::withoutTenantScope()->findOrFail($cashierId),
            Invoice::withoutTenantScope()->findOrFail($invoice3->id),
            [['method' => 'bkash', 'amount_minor' => 40_000, 'reference' => 'SQUAT-RACE']],
            'squat-race',
        );

        return 'done:'.$result['settlement_id'];
    };
    $squat = fn () => function () use ($tenant, $branch, $cashierId, $invoice4) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        $payment = app(BillingActions::class)->recordPayment(
            $branch,
            'bkash',
            40_000,
            [$invoice4->id => 40_000],
            'squat-race',
            TenantMembership::withoutTenantScope()->findOrFail($cashierId),
            null,
            'SQUAT-DIRECT',
        );

        return 'done:'.$payment->id;
    };
    [$results, $blocked] = mtRaceRun('invoices', $invoice3->id, [$settle(), $squat()]);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toStartWith('done:')
        ->and($results[1])->toContain('already used')
        ->and(MultiTenderSettlement::query()->count())->toBe(2)
        ->and(Payment::query()->count())->toBe(2)
        ->and($invoice4->fresh()->balance_minor_cache)->toBe(40_000);
});

test('settlement replay takes the identity gate before reading the winner back', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
    [$tenant, $branch, $members, $customer] = mtWorld();
    $GLOBALS['mt_race_tenant_id'] = $tenant->id;
    $invoice = mtInvoice($tenant, $branch, $customer, 40_000, 1);
    $tenders = [['method' => 'bkash', 'amount_minor' => 40_000, 'reference' => 'GATE-REPLAY']];
    $winner = app(BillingActions::class)->settleInvoiceMultiTender($members['cashier'], $invoice, $tenders, 'gate-replay');
    $cashierId = $members['cashier']->id;

    // A rival holding the identity gate: the same-key retry must
    // queue on the gate and re-read the actor under it, never
    // replay the committed winner through a pre-gate shortcut.
    // Suspending the cashier while the retry is queued must
    // therefore deny the readback.
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-mt-race-'.getmypid().'-'.Str::random(8);
    mkdir($dir, 0777, true);
    $holder = mtRaceChild($dir, 'holder', function () use ($dir, $tenant) {
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["dinevara-billing-identity:{$tenant->id}:gate-replay"]);
        file_put_contents("{$dir}/locked", '1');
        mtRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $worker = mtRaceChild($dir, 'worker0', function () use ($tenant, $cashierId, $invoice, $tenders) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        $result = app(BillingActions::class)->settleInvoiceMultiTender(
            TenantMembership::withoutTenantScope()->findOrFail($cashierId),
            Invoice::withoutTenantScope()->findOrFail($invoice->id),
            $tenders,
            'gate-replay',
        );

        return 'done:'.$result['settlement_id'];
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    mtRaceWaitFile("{$dir}/locked");
    touch("{$dir}/worker0.go");
    $blocked = false;
    $deadline = microtime(true) + 10;
    while (microtime(true) < $deadline) {
        $backendPid = @file_get_contents("{$dir}/worker0.pid");
        if ($backendPid !== false && $backendPid !== '') {
            $row = DB::selectOne('SELECT cardinality(pg_blocking_pids(?)) AS blockers', [(int) $backendPid]);
            if ((int) $row->blockers > 0) {
                $blocked = true;
                break;
            }
        }
        if (file_exists("{$dir}/worker0.txt")) {
            break;
        }
        usleep(50_000);
    }
    DB::table('tenant_memberships')->where('id', $cashierId)->update(['status' => 'suspended']);
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($worker, $status);
    $result = (string) @file_get_contents("{$dir}/worker0.txt");
    DB::beginTransaction();

    expect($blocked)->toBeTrue()
        ->and($result)->toStartWith('error:')
        ->and($result)->not->toContain('done:'.$winner['settlement_id'])
        ->and(MultiTenderSettlement::query()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1);
});
