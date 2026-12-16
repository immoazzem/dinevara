<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Payment;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Genuine concurrency evidence: two OS processes race recordPayment()
 * against the same PostgreSQL database at the same time. These tests
 * only run on PostgreSQL (CI); the sequential stale-balance test in
 * ConcurrencyTest remains as a deterministic guard test and is not a
 * substitute for this simultaneous execution.
 */
function concurrentPayScript(): string
{
    $path = storage_path('framework/testing/concurrent-pay.php');
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, <<<'PHP'
<?php
// args: tenantId branchId invoiceId amountMinor idempotencyKey
[$tenantId, $branchId, $invoiceId, $amount, $key] = array_slice($argv, 1);
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$tenant = App\Modules\Platform\Models\Tenant::findOrFail((int) $tenantId);
app(App\Modules\Tenancy\TenantContext::class)->set($tenant);
$branch = App\Modules\Floor\Models\Branch::findOrFail((int) $branchId);

try {
    $payment = app(App\Modules\Billing\Actions\BillingActions::class)->recordPayment(
        $branch, 'bkash', (int) $amount, [(int) $invoiceId => (int) $amount], $key,
    );
    echo 'OK '.$payment->id.PHP_EOL;
} catch (Illuminate\Validation\ValidationException $e) {
    echo 'REJECTED '.collect($e->errors())->flatten()->first().PHP_EOL;
}
PHP);

    return $path;
}

function racePayments(string $script, array $argsA, array $argsB): array
{
    $php = PHP_BINARY;
    $procs = [];
    foreach ([$argsA, $argsB] as $i => $args) {
        $cmd = array_merge([$php, $script], array_map('strval', $args));
        $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $procs[$i.'pipes'] = $pipes;
    }
    $outputs = [];
    foreach ([0, 1] as $i) {
        $outputs[$i] = trim(stream_get_contents($procs[$i.'pipes'][1]).stream_get_contents($procs[$i.'pipes'][2]));
        proc_close($procs[$i]);
    }

    return $outputs;
}

test('two simultaneous submissions with the same idempotency key create one payment', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Concurrency evidence requires PostgreSQL.');
    }

    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);

    $key = (string) Str::uuid();
    $args = [$tenant->id, $branch->id, $invoice->id, 28000, $key];

    // RefreshDatabase wraps the test in a transaction; the racing
    // processes can only see committed data, so commit the setup and
    // clean up by deleting the tenant (FK cascades) afterwards.
    DB::commit();
    try {
        $outputs = racePayments(concurrentPayScript(), $args, $args);

        expect(Payment::query()->where('idempotency_key', $key)->count())->toBe(1)
            ->and($invoice->fresh()->paid_minor_cache)->toBe(28000)
            ->and($invoice->fresh()->status)->toBe('paid')
            ->and(collect($outputs)->filter(fn ($o) => str_starts_with($o, 'OK')))->toHaveCount(2); // loser returns winner's payment
    } finally {
        $tenant->delete();
    }
});

test('two simultaneous full payments with different keys cannot over-allocate', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Concurrency evidence requires PostgreSQL.');
    }

    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $invoice = app(BillingActions::class)->issueForSession($session);

    DB::commit();
    try {
        $outputs = racePayments(
            concurrentPayScript(),
            [$tenant->id, $branch->id, $invoice->id, 28000, (string) Str::uuid()],
            [$tenant->id, $branch->id, $invoice->id, 28000, (string) Str::uuid()],
        );

        $ok = collect($outputs)->filter(fn ($o) => str_starts_with($o, 'OK'));
        $rejected = collect($outputs)->filter(fn ($o) => str_starts_with($o, 'REJECTED'));

        expect($ok)->toHaveCount(1)
            ->and($rejected)->toHaveCount(1)
            ->and(Payment::query()->count())->toBe(1)
            ->and($invoice->fresh()->paid_minor_cache)->toBe(28000);
    } finally {
        $tenant->delete();
    }
});
