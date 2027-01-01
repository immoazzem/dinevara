<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\CreditLedgerEntry;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\OutstandingFollowup;
use App\Modules\Billing\Models\Payment;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Ordering\Models\Order;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Platform\ReportsService;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @return array<int, mixed> */
function creditWorld(): array
{
    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    $otherBranch = $tenant->branches()->create(['name' => 'Other', 'slug' => 'other', 'is_active' => true]);
    $members = [];
    foreach (['owner', 'manager', 'cashier', 'waiter', 'accountant'] as $role) {
        $members[$role] = TenantMembership::factory()->create([
            'tenant_id' => $tenant->id, 'role' => $role, 'status' => 'active', 'branch_id' => $branch->id,
        ]);
    }
    $members['other_manager'] = TenantMembership::factory()->create([
        'tenant_id' => $tenant->id, 'role' => 'manager', 'status' => 'active', 'branch_id' => $otherBranch->id,
    ]);
    $customer = Customer::create([
        'tenant_id' => $tenant->id, 'name' => 'Credit Guest',
        'phone' => '017'.random_int(10000000, 99999999), 'status' => 'active',
    ]);

    return [$tenant, $branch, $otherBranch, $members, $customer];
}

function creditInvoice($tenant, $branch, ?Customer $customer, int $totalMinor, int $invoiceNo, ?string $businessDate = null, ?Order $order = null): Invoice
{
    return Invoice::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'order_id' => $order?->id,
        'loyalty_customer_id' => $customer?->id,
        'business_date' => $businessDate ?? now('Asia/Dhaka')->toDateString(),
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

test('customer credit grant apply and reversal reconcile from the append-only ledger', function () {
    [$tenant, $branch, , $members, $customer] = creditWorld();
    $billing = app(BillingActions::class);
    $invoice = creditInvoice($tenant, $branch, $customer, 80_000, 1);
    $otherCustomer = Customer::create([
        'tenant_id' => $tenant->id, 'name' => 'Other Guest',
        'phone' => '018'.random_int(10000000, 99999999), 'status' => 'active',
    ]);

    // Credits are owner/manager only (plan 10.4), branch-pinned.
    expect(fn () => $billing->grantCustomerCredit($members['cashier'], $branch, $customer, 50_000, 'credit_note', 'credit-grant-1'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $billing->grantCustomerCredit($members['other_manager'], $branch, $customer, 50_000, 'credit_note', 'credit-grant-1'))
        ->toThrow(AuthorizationException::class);

    $grant = $billing->grantCustomerCredit($members['manager'], $branch, $customer, 50_000, 'credit_note', 'credit-grant-1');
    $replay = $billing->grantCustomerCredit($members['owner'], $branch, $customer, 50_000, 'credit_note', 'credit-grant-1');
    expect($replay->id)->toBe($grant->id)
        ->and($billing->customerCreditBalance($members['manager'], $customer))->toBe(50_000)
        ->and(fn () => $billing->grantCustomerCredit($members['manager'], $branch, $customer, 51_000, 'credit_note', 'credit-grant-1'))
        ->toThrow(ValidationException::class);

    // Application is allocation-like: it settles the invoice
    // balance without minting a cash payment.
    $application = $billing->applyCustomerCredit($members['manager'], $customer, $invoice, 30_000, 'credit-apply-1');
    expect($invoice->fresh()->paid_minor_cache)->toBe(0)
        ->and($invoice->fresh()->netCreditAppliedMinor())->toBe(30_000)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(50_000)
        ->and($invoice->fresh()->status)->toBe('partially_paid')
        ->and($billing->customerCreditBalance($members['manager'], $customer))->toBe(20_000)
        ->and(Payment::query()->count())->toBe(0)
        // Over-application and another customer's credit both fail.
        ->and(fn () => $billing->applyCustomerCredit($members['manager'], $customer, $invoice, 20_001, 'credit-apply-2'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $billing->applyCustomerCredit($members['manager'], $otherCustomer, $invoice, 1_000, 'credit-apply-3'))
        ->toThrow(ValidationException::class);

    // Reversing part of the application restores both balances
    // by a new entry; the original entry is untouched.
    $billing->reverseCustomerCredit($members['manager'], $application, 10_000, 'Applied to wrong bill', 'credit-reverse-1');
    expect($invoice->fresh()->paid_minor_cache)->toBe(0)
        ->and($invoice->fresh()->netCreditAppliedMinor())->toBe(20_000)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(60_000)
        ->and($billing->customerCreditBalance($members['manager'], $customer))->toBe(30_000)
        ->and(CreditLedgerEntry::query()->count())->toBe(3);

    // Grant reversal cannot take the derived balance below zero:
    // ৳300 is available, so reversing ৳301 of the grant fails,
    // reversing ৳300 succeeds and leaves exactly zero.
    expect(fn () => $billing->reverseCustomerCredit($members['manager'], $grant, 30_100, 'Too much', 'credit-reverse-2'))
        ->toThrow(ValidationException::class);
    $billing->reverseCustomerCredit($members['owner'], $grant, 30_000, 'Credit note cancelled', 'credit-reverse-3');
    expect($billing->customerCreditBalance($members['manager'], $customer))->toBe(0)
        // A reversal entry itself cannot be reversed.
        ->and(fn () => $billing->reverseCustomerCredit(
            $members['owner'],
            CreditLedgerEntry::query()->where('entry_type', 'credit_reversed')->firstOrFail(),
            1_000,
            'Undo the undo',
            'credit-reverse-4',
        ))->toThrow(ValidationException::class);
});

test('overpayment credit grant cannot exceed the unallocated captured payment', function () {
    [$tenant, $branch, , $members, $customer] = creditWorld();
    $billing = app(BillingActions::class);
    $invoice = creditInvoice($tenant, $branch, $customer, 60_000, 1);
    // Captured ৳1,000, allocated ৳600: at most ৳400 of
    // refundable overpayment credit exists.
    $payment = $billing->recordPayment($branch, 'bkash', 100_000, [$invoice->id => 60_000], 'overpay-1', $members['cashier']);

    $otherCustomer = Customer::create([
        'tenant_id' => $tenant->id, 'name' => 'Wrong Recipient',
        'phone' => '019'.random_int(10000000, 99999999), 'status' => 'active',
    ]);
    // Source-payment credit is bound to the customer behind the
    // allocated invoice; another customer cannot receive it.
    expect(fn () => $billing->grantCustomerCredit($members['manager'], $branch, $otherCustomer, 10_000, 'overpayment', 'overpay-grant-wrong', $payment))
        ->toThrow(ValidationException::class)
        ->and(fn () => $billing->grantCustomerCredit($members['manager'], $branch, $customer, 40_001, 'overpayment', 'overpay-grant-1', $payment))
        ->toThrow(ValidationException::class);
    $billing->grantCustomerCredit($members['manager'], $branch, $customer, 40_000, 'overpayment', 'overpay-grant-2', $payment);
    expect($billing->customerCreditBalance($members['manager'], $customer))->toBe(40_000)
        ->and(fn () => $billing->grantCustomerCredit($members['manager'], $branch, $customer, 1, 'overpayment', 'overpay-grant-3', $payment))
        ->toThrow(ValidationException::class);

    // A payment allocated across two customers has no single
    // recipient for its unallocated remainder.
    $invoiceOther = creditInvoice($tenant, $branch, $otherCustomer, 60_000, 2);
    $invoiceMine = creditInvoice($tenant, $branch, $customer, 60_000, 3);
    $sharedPayment = $billing->recordPayment($branch, 'bkash', 150_000, [$invoiceMine->id => 60_000, $invoiceOther->id => 60_000], 'overpay-shared', $members['cashier']);
    expect(fn () => $billing->grantCustomerCredit($members['manager'], $branch, $customer, 10_000, 'overpayment', 'overpay-grant-shared', $sharedPayment))
        ->toThrow(ValidationException::class);
});

test('credit settlement stays separate from collected cash in paid cache loyalty and reports', function () {
    [$tenant, $branch, , $members, $customer] = creditWorld();
    $billing = app(BillingActions::class);
    $invoice = creditInvoice($tenant, $branch, $customer, 100_000, 1);
    $billing->recordPayment($branch, 'bkash', 60_000, [$invoice->id => 60_000], 'credit-cash-part', $members['cashier']);
    $billing->grantCustomerCredit($members['manager'], $branch, $customer, 40_000, 'credit_note', 'credit-report-grant');
    $billing->applyCustomerCredit($members['manager'], $customer, $invoice, 40_000, 'credit-report-apply');

    expect($invoice->fresh()->paid_minor_cache)->toBe(60_000)
        ->and($invoice->fresh()->netCreditAppliedMinor())->toBe(40_000)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0)
        ->and($invoice->fresh()->status)->toBe('paid')
        // Loyalty earns on the ৳600 actually collected, not the
        // ৳400 settled by credit.
        ->and($customer->fresh()->loyalty_points_cache)->toBe(6);

    $reports = app(ReportsService::class);
    $today = Carbon::parse(now('Asia/Dhaka')->toDateString());
    $dashboard = $reports->dashboard($branch, $today);
    $financial = $reports->financial($branch, $today, $today);
    expect($dashboard['paid_minor'])->toBe(60_000)
        ->and($dashboard['credit_applied_minor'])->toBe(40_000)
        ->and($dashboard['written_off_minor'])->toBe(0)
        ->and((int) $financial[0]->paid)->toBe(60_000)
        ->and((int) $financial[0]->credit_applied)->toBe(40_000)
        ->and((int) $financial[0]->written_off)->toBe(0);
});

test('aged outstanding list, reminders and owner-only write-off reconcile', function () {
    [$tenant, $branch, , $members, $customer] = creditWorld();
    $billing = app(BillingActions::class);
    $old = creditInvoice($tenant, $branch, $customer, 70_000, 1, now('Asia/Dhaka')->subDays(45)->toDateString());
    $fresh = creditInvoice($tenant, $branch, $customer, 20_000, 2);
    $settled = creditInvoice($tenant, $branch, $customer, 10_000, 3);
    $billing->recordPayment($branch, 'bkash', 10_000, [$settled->id => 10_000], 'outstanding-settle', $members['cashier']);

    $list = $billing->outstandingInvoices($members['cashier'], $branch);
    expect(collect($list)->pluck('invoice_id')->all())->toBe([$old->id, $fresh->id])
        ->and($list[0]['age_bucket'])->toBe('31-60')
        ->and($list[0]['state'])->toBe('open')
        ->and($list[0]['balance_minor'])->toBe(70_000)
        ->and($list[0]['customer_id'])->toBe($customer->id);

    $billing->remindOutstanding($members['cashier'], $old, 'Called guest', 'remind-1');
    $billing->remindOutstanding($members['manager'], $old, 'Called guest', 'remind-1');
    expect(OutstandingFollowup::query()->count())->toBe(1)
        ->and($billing->outstandingInvoices($members['manager'], $branch)[0]['state'])->toBe('reminded');

    // Write-off is owner-only and capped at the collectible balance.
    expect(fn () => $billing->writeOffOutstanding($members['manager'], $old, 20_000, 'Uncollectible', 'writeoff-1'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $billing->writeOffOutstanding($members['owner'], $old, 70_001, 'Uncollectible', 'writeoff-1'))
        ->toThrow(ValidationException::class);

    $writeOff = $billing->writeOffOutstanding($members['owner'], $old, 20_000, 'Partial goodwill', 'writeoff-2');
    expect($old->fresh()->balance_minor_cache)->toBe(50_000)
        ->and($old->fresh()->paid_minor_cache)->toBe(0);

    // The written-off part is no longer collectible.
    expect(fn () => $billing->recordPayment($branch, 'bkash', 50_001, [$old->id => 50_001], 'outstanding-overpay', $members['cashier']))
        ->toThrow(ValidationException::class);
    $billing->recordPayment($branch, 'bkash', 50_000, [$old->id => 50_000], 'outstanding-pay-rest', $members['cashier']);
    expect($old->fresh()->balance_minor_cache)->toBe(0)
        ->and($old->fresh()->status)->toBe('written_off')
        ->and(collect($billing->outstandingInvoices($members['manager'], $branch))->pluck('invoice_id')->all())
        ->toBe([$fresh->id]);

    // Owner reversal of the write-off reopens exactly that part.
    $billing->reverseOutstandingWriteOff($members['owner'], $writeOff, 20_000, 'Guest returned', 'writeoff-reverse-1');
    expect($old->fresh()->balance_minor_cache)->toBe(20_000)
        ->and($old->fresh()->status)->toBe('partially_paid');
});

test('migration 000039 rollback refuses while credit or follow-up evidence exists', function () {
    [$tenant, $branch, , $members, $customer] = creditWorld();
    $billing = app(BillingActions::class);
    $legacyInvoice = creditInvoice($tenant, $branch, $customer, 10_000, 1);
    $grant = $billing->grantCustomerCredit($members['manager'], $branch, $customer, 10_000, 'credit_note', 'rollback-credit-1');
    $migration = require database_path('migrations/2026_12_31_000039_customer_credit_and_outstanding.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and(Schema::hasTable('credit_ledger_entries'))->toBeTrue()
        // Append-only at the model layer too.
        ->and(fn () => $grant->forceFill(['amount_minor' => 1])->save())->toThrow(RuntimeException::class);

    if (DB::connection()->getDriverName() === 'pgsql') {
        // Bulk writes are trigger-blocked too; only the test's
        // own schema teardown may drop the guard to reach the
        // clean-rollback path.
        expect(fn () => DB::transaction(fn () => DB::table('credit_ledger_entries')->delete()))->toThrow(Throwable::class);
        DB::statement('DROP TRIGGER IF EXISTS credit_ledger_entries_append_only ON credit_ledger_entries');
        DB::statement('DROP TRIGGER IF EXISTS outstanding_followups_append_only ON outstanding_followups');
    }
    DB::table('credit_ledger_entries')->delete();
    $migration->down();
    expect(Schema::hasTable('credit_ledger_entries'))->toBeFalse()
        ->and(Schema::hasTable('outstanding_followups'))->toBeFalse();
    // Legacy code paths keep working with the tables rolled
    // back, and down/up are safe to repeat.
    expect($billing->voidInvoice($legacyInvoice, 'legacy rollback', $members['owner'])->status)->toBe('voided');
    $migration->down();
    $migration->up();
    $migration->up();
    expect(Schema::hasTable('credit_ledger_entries'))->toBeTrue()
        ->and(Schema::hasTable('outstanding_followups'))->toBeTrue();
});

/** Fork helpers mirroring the refund race proof. */
function creditRaceChild(string $dir, string $name, callable $fn): int
{
    $pid = pcntl_fork();
    if ($pid === 0) {
        try {
            DB::purge();
            DB::reconnect();
            file_put_contents("{$dir}/{$name}.pid", (string) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
            creditRaceWaitFile("{$dir}/{$name}.go");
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

function creditRaceWaitFile(string $path, int $timeoutSeconds = 30): bool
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
 * Hold one row while both workers start; each must prove
 * pg_blocking_pids contention before release.
 *
 * @param  array<int, callable(): ?string>  $workers
 * @return array{list<string>, list<bool>}
 */
function creditRaceRun(string $table, int $rowId, array $workers): array
{
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-credit-race-'.getmypid().'-'.Str::random(8);
    mkdir($dir, 0777, true);
    $holder = creditRaceChild($dir, 'holder', function () use ($dir, $table, $rowId) {
        DB::beginTransaction();
        DB::table($table)->where('id', $rowId)->lockForUpdate()->first();
        file_put_contents("{$dir}/locked", '1');
        creditRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $pids = [];
    foreach ($workers as $i => $worker) {
        $pids[$i] = creditRaceChild($dir, "worker{$i}", $worker);
    }
    DB::reconnect();
    touch("{$dir}/holder.go");
    creditRaceWaitFile("{$dir}/locked");
    $blocked = [];
    foreach ($workers as $i => $worker) {
        // Start workers one at a time and prove each is blocked
        // before starting the next: lock-queue order is then
        // deterministic, which is what exposes hierarchy
        // inversions as genuine deadlocks instead of timing luck.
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
    $tenantId = $GLOBALS['credit_race_tenant_id'] ?? null;
    if (! $tenantId) {
        return;
    }
    DB::commit();
    if (DB::connection()->getDriverName() === 'pgsql') {
        DB::statement('ALTER TABLE credit_ledger_entries DISABLE TRIGGER credit_ledger_entries_append_only');
        DB::statement('ALTER TABLE outstanding_followups DISABLE TRIGGER outstanding_followups_append_only');
    }
    foreach (['domain_event_outbox', 'outstanding_followups', 'credit_ledger_entries', 'loyalty_transactions', 'payment_allocations', 'payments', 'invoices', 'orders', 'customers', 'tenant_memberships', 'branches'] as $table) {
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
            DB::table($table)->where('tenant_id', $tenantId)->delete();
        }
    }
    if (DB::connection()->getDriverName() === 'pgsql') {
        DB::statement('ALTER TABLE credit_ledger_entries ENABLE TRIGGER credit_ledger_entries_append_only');
        DB::statement('ALTER TABLE outstanding_followups ENABLE TRIGGER outstanding_followups_append_only');
    }
    DB::table('tenants')->where('id', $tenantId)->delete();
    $GLOBALS['credit_race_tenant_id'] = null;
    DB::beginTransaction();
});

test('competing credit applications and write-off versus payment serialise on locked rows', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
    [$tenant, $branch, , $members, $customer] = creditWorld();
    $GLOBALS['credit_race_tenant_id'] = $tenant->id;
    $billing = app(BillingActions::class);
    $invoiceA = creditInvoice($tenant, $branch, $customer, 80_000, 1);
    $invoiceB = creditInvoice($tenant, $branch, $customer, 80_000, 2);
    $billing->grantCustomerCredit($members['manager'], $branch, $customer, 50_000, 'credit_note', 'race-grant');
    $managerId = $members['manager']->id;
    $ownerId = $members['owner']->id;
    $cashierId = $members['cashier']->id;

    // Two ৳400 applications against ৳500 of credit: exactly one
    // lands, the derived balance never goes negative.
    $apply = fn (int $invoiceId, string $key) => function () use ($tenant, $managerId, $customer, $invoiceId, $key) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        app(BillingActions::class)->applyCustomerCredit(
            TenantMembership::withoutTenantScope()->findOrFail($managerId),
            Customer::withoutTenantScope()->findOrFail($customer->id),
            Invoice::withoutTenantScope()->findOrFail($invoiceId),
            40_000,
            $key,
        );

        return 'done';
    };
    [$results, $blocked] = creditRaceRun('customers', $customer->id, [
        $apply($invoiceA->id, 'race-apply-a'),
        $apply($invoiceB->id, 'race-apply-b'),
    ]);
    sort($results);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toBe('done')
        ->and($results[1])->toStartWith('error:')
        ->and($billing->customerCreditBalance($members['manager'], $customer))->toBe(10_000);

    // Owner write-off of the whole remaining balance racing a
    // cashier collecting it: exactly one settles the invoice.
    $invoiceC = creditInvoice($tenant, $branch, $customer, 30_000, 3);
    [$results, $blocked] = creditRaceRun('invoices', $invoiceC->id, [
        function () use ($tenant, $ownerId, $invoiceC) {
            app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
            app(BillingActions::class)->writeOffOutstanding(
                TenantMembership::withoutTenantScope()->findOrFail($ownerId),
                Invoice::withoutTenantScope()->findOrFail($invoiceC->id),
                30_000,
                'Race write-off',
                'race-writeoff',
            );

            return 'done';
        },
        function () use ($tenant, $branch, $cashierId, $invoiceC) {
            app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
            app(BillingActions::class)->recordPayment(
                $branch,
                'bkash',
                30_000,
                [$invoiceC->id => 30_000],
                'race-collect',
                TenantMembership::withoutTenantScope()->findOrFail($cashierId),
            );

            return 'done';
        },
    ]);
    sort($results);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toBe('done')
        ->and($results[1])->toStartWith('error:')
        ->and($invoiceC->fresh()->balance_minor_cache)->toBe(0);
});

test('credit grant application and write-off do not deadlock sibling invoice payments', function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
    [$tenant, $branch, , $members, $customer] = creditWorld();
    $GLOBALS['credit_race_tenant_id'] = $tenant->id;
    $billing = app(BillingActions::class);
    $managerId = $members['manager']->id;
    $ownerId = $members['owner']->id;
    $cashierId = $members['cashier']->id;
    $makeOrder = fn (string $key) => Order::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
        'channel' => 'pos', 'type' => 'takeaway', 'business_date' => now('Asia/Dhaka')->toDateString(),
        'order_status' => 'accepted', 'fulfilment_status' => 'preparing',
        'payment_status_cache' => 'unpaid', 'idempotency_key' => $key, 'placed_at' => now(),
    ]);
    $pay = fn (int $invoiceId, int $amount, string $key) => function () use ($tenant, $branch, $cashierId, $invoiceId, $amount, $key) {
        app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
        app(BillingActions::class)->recordPayment(
            $branch, 'bkash', $amount, [$invoiceId => $amount], $key,
            TenantMembership::withoutTenantScope()->findOrFail($cashierId),
        );

        return 'done';
    };

    // Sibling invoices on one order/customer: credit settles A
    // while a payment collects B. Payment locks invoice ->
    // order -> branch -> customer, so credit must take the
    // same hierarchy instead of customer before order/branch.
    $order = $makeOrder('race-sibling-order');
    $invoiceA = creditInvoice($tenant, $branch, $customer, 80_000, 1, null, $order);
    $invoiceB = creditInvoice($tenant, $branch, $customer, 80_000, 2, null, $order);
    $billing->grantCustomerCredit($members['manager'], $branch, $customer, 50_000, 'credit_note', 'race-sibling-grant');
    [$results, $blocked] = creditRaceRun('customers', $customer->id, [
        function () use ($tenant, $managerId, $customer, $invoiceA) {
            app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
            app(BillingActions::class)->applyCustomerCredit(
                TenantMembership::withoutTenantScope()->findOrFail($managerId),
                Customer::withoutTenantScope()->findOrFail($customer->id),
                Invoice::withoutTenantScope()->findOrFail($invoiceA->id),
                40_000, 'race-sibling-apply',
            );

            return 'done';
        },
        $pay($invoiceB->id, 80_000, 'race-sibling-pay'),
    ]);
    expect($blocked)->toBe([true, true])
        ->and($results)->toBe(['done', 'done'])
        ->and($invoiceA->fresh()->balance_minor_cache)->toBe(40_000)
        ->and($invoiceA->fresh()->paid_minor_cache)->toBe(0)
        ->and($invoiceB->fresh()->balance_minor_cache)->toBe(0);

    // A credit-note grant racing a payment: the ledger insert's
    // branch FK must not invert branch -> customer.
    $invoiceC = creditInvoice($tenant, $branch, $customer, 30_000, 3, null, $makeOrder('race-grant-order'));
    [$results, $blocked] = creditRaceRun('customers', $customer->id, [
        function () use ($tenant, $branch, $managerId, $customer) {
            app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
            app(BillingActions::class)->grantCustomerCredit(
                TenantMembership::withoutTenantScope()->findOrFail($managerId),
                $branch,
                Customer::withoutTenantScope()->findOrFail($customer->id),
                10_000, 'credit_note', 'race-grant-note',
            );

            return 'done';
        },
        $pay($invoiceC->id, 30_000, 'race-grant-pay'),
    ]);
    expect($blocked)->toBe([true, true])->and($results)->toBe(['done', 'done']);

    // Write-off on sibling D racing payment on E: follow-up
    // insert branch FK + order refresh must follow invoice ->
    // order -> branch.
    $order2 = $makeOrder('race-writeoff-order');
    $invoiceD = creditInvoice($tenant, $branch, $customer, 30_000, 4, null, $order2);
    $invoiceE = creditInvoice($tenant, $branch, $customer, 30_000, 5, null, $order2);
    [$results, $blocked] = creditRaceRun('branches', $branch->id, [
        function () use ($tenant, $ownerId, $invoiceD) {
            app(TenantContext::class)->set(Tenant::query()->findOrFail($tenant->id));
            app(BillingActions::class)->writeOffOutstanding(
                TenantMembership::withoutTenantScope()->findOrFail($ownerId),
                Invoice::withoutTenantScope()->findOrFail($invoiceD->id),
                30_000, 'Race sibling write-off', 'race-sibling-writeoff',
            );

            return 'done';
        },
        $pay($invoiceE->id, 30_000, 'race-writeoff-pay'),
    ]);
    expect($blocked)->toBe([true, true])
        ->and($results)->toBe(['done', 'done'])
        ->and($invoiceD->fresh()->balance_minor_cache)->toBe(0)
        ->and($invoiceE->fresh()->balance_minor_cache)->toBe(0);
});

test('overpayment grant rejects a mixed known and unknown recipient allocation', function () {
    [$tenant, $branch, , $members, $customer] = creditWorld();
    $billing = app(BillingActions::class);
    $known = creditInvoice($tenant, $branch, $customer, 60_000, 1);
    $unknown = creditInvoice($tenant, $branch, null, 60_000, 2);
    $payment = $billing->recordPayment($branch, 'bkash', 150_000, [$known->id => 60_000, $unknown->id => 60_000], 'overpay-mixed-unknown', $members['cashier']);

    expect(fn () => $billing->grantCustomerCredit($members['manager'], $branch, $customer, 10_000, 'overpayment', 'overpay-grant-mixed-unknown', $payment))
        ->toThrow(ValidationException::class)
        ->and($billing->customerCreditBalance($members['manager'], $customer))->toBe(0);
});

test('loyalty earn reconciles the delta when a settled invoice reopens and resettles in cash', function () {
    [$tenant, $branch, , $members, $customer] = creditWorld();
    $billing = app(BillingActions::class);
    $invoice = creditInvoice($tenant, $branch, $customer, 100_000, 1);
    $billing->recordPayment($branch, 'bkash', 60_000, [$invoice->id => 60_000], 'loyalty-delta-cash-1', $members['cashier']);
    $billing->grantCustomerCredit($members['manager'], $branch, $customer, 40_000, 'credit_note', 'loyalty-delta-grant');
    $application = $billing->applyCustomerCredit($members['manager'], $customer, $invoice, 40_000, 'loyalty-delta-apply');
    expect($customer->fresh()->loyalty_points_cache)->toBe(6);

    // Reopening by reversing the credit, then collecting the
    // reopened part in cash, must top earn up to the cumulative
    // collected-cash target (10), not stay at the first earn (6).
    // A rate change in between must not reprice the delta: the
    // snapshotted award rate governs the whole invoice.
    $billing->reverseCustomerCredit($members['manager'], $application, 40_000, 'Guest paid cash instead', 'loyalty-delta-reverse');
    app(TenantSettings::class)->set('loyalty_points_per_100', 5);
    $billing->recordPayment($branch, 'bkash', 40_000, [$invoice->id => 40_000], 'loyalty-delta-cash-2', $members['cashier']);
    expect($invoice->fresh()->paid_minor_cache)->toBe(100_000)
        ->and($invoice->fresh()->balance_minor_cache)->toBe(0)
        ->and($customer->fresh()->loyalty_points_cache)->toBe(10);

    // Replay of the settlement earn is a no-op.
    app(LoyaltyService::class)->earnForPaidInvoice($invoice->fresh());
    expect($customer->fresh()->loyalty_points_cache)->toBe(10);
});

test('loyalty earn delta survives write-off reversal and refund then recollection', function () {
    [$tenant, $branch, , $members, $customer] = creditWorld();
    $billing = app(BillingActions::class);
    $invoice = creditInvoice($tenant, $branch, $customer, 100_000, 1);
    $payment = $billing->recordPayment($branch, 'bkash', 60_000, [$invoice->id => 60_000], 'loyalty-wo-cash-1', $members['cashier']);
    $writeOff = $billing->writeOffOutstanding($members['owner'], $invoice, 40_000, 'Goodwill', 'loyalty-wo-1');
    expect($customer->fresh()->loyalty_points_cache)->toBe(6);

    $billing->reverseOutstandingWriteOff($members['owner'], $writeOff, 40_000, 'Guest returned', 'loyalty-wo-reverse');
    $billing->recordPayment($branch, 'bkash', 40_000, [$invoice->id => 40_000], 'loyalty-wo-cash-2', $members['cashier']);
    expect($customer->fresh()->loyalty_points_cache)->toBe(10);

    // Refund then credit reversal then recollection: settle
    // ৳600 cash + ৳400 credit (earn 6), refund ৳400 cash
    // (paid ৳200, earn reconciles down to 2), reverse the
    // credit (balance ৳400 reopens), recollect ৳400 cash
    // (paid ৳600, settled): earn tops back up to exactly 6.
    $invoice2 = creditInvoice($tenant, $branch, $customer, 100_000, 2);
    $payment2 = $billing->recordPayment($branch, 'bkash', 60_000, [$invoice2->id => 60_000], 'loyalty-rf-cash-1', $members['cashier']);
    $billing->grantCustomerCredit($members['manager'], $branch, $customer, 40_000, 'credit_note', 'loyalty-rf-grant');
    $application2 = $billing->applyCustomerCredit($members['manager'], $customer, $invoice2, 40_000, 'loyalty-rf-apply');
    expect($customer->fresh()->loyalty_points_cache)->toBe(16);
    $refund = $billing->requestRefund($members['cashier'], $payment2, $invoice2, 40_000, 'guest_request', 'loyalty-rf-refund');
    $billing->approveRefund($refund, $members['owner']);
    $billing->payRefund($members['cashier'], $refund);
    expect($invoice2->fresh()->paid_minor_cache)->toBe(20_000)
        ->and($customer->fresh()->loyalty_points_cache)->toBe(12);
    $billing->reverseCustomerCredit($members['manager'], $application2, 40_000, 'Guest paid cash instead', 'loyalty-rf-reverse');
    $billing->recordPayment($branch, 'bkash', 40_000, [$invoice2->id => 40_000], 'loyalty-rf-cash-2', $members['cashier']);
    app(LoyaltyService::class)->earnForPaidInvoice($invoice2->fresh());
    expect($invoice2->fresh()->paid_minor_cache)->toBe(60_000)
        ->and($invoice2->fresh()->balance_minor_cache)->toBe(0)
        ->and($customer->fresh()->loyalty_points_cache)->toBe(16);
});
