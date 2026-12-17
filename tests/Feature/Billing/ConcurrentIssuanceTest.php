<?php

use App\Modules\Billing\Models\Invoice;
use App\Modules\Ordering\Actions\PlaceOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Genuine concurrency evidence for invoice issuance: two OS processes
 * race issueForSession() on the same table session against PostgreSQL.
 * Exactly one may bill the items; the other must be rejected, and no
 * order item may appear on two invoices.
 */
function concurrentIssueScript(): string
{
    $path = storage_path('framework/testing/concurrent-issue.php');
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, <<<'PHP'
<?php
// args: tenantId sessionId
[$tenantId, $sessionId] = array_slice($argv, 1);
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$tenant = App\Modules\Platform\Models\Tenant::findOrFail((int) $tenantId);
app(App\Modules\Tenancy\TenantContext::class)->set($tenant);
$session = App\Modules\Floor\Models\TableSession::findOrFail((int) $sessionId);

try {
    $invoice = app(App\Modules\Billing\Actions\BillingActions::class)->issueForSession($session);
    echo 'OK '.$invoice->id.PHP_EOL;
} catch (Illuminate\Validation\ValidationException $e) {
    echo 'REJECTED '.collect($e->errors())->flatten()->first().PHP_EOL;
}
PHP);

    return $path;
}

test('concurrent issuance bills the same items only once', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Genuine concurrency requires PostgreSQL.');
    }

    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);

    // Subprocesses cannot see uncommitted test data; commit setup.
    DB::commit();

    $script = concurrentIssueScript();
    $procs = [];
    foreach ([0, 1] as $i) {
        $procs[$i] = proc_open(
            [PHP_BINARY, $script, (string) $tenant->id, (string) $session->id],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $procs[$i.'pipes'] = $pipes;
    }
    $outputs = [];
    foreach ([0, 1] as $i) {
        $outputs[$i] = trim(stream_get_contents($procs[$i.'pipes'][1]).stream_get_contents($procs[$i.'pipes'][2]));
        proc_close($procs[$i]);
    }

    $ok = collect($outputs)->filter(fn ($o) => str_starts_with($o, 'OK'))->count();
    $rejected = collect($outputs)->filter(fn ($o) => str_starts_with($o, 'REJECTED'))->count();

    expect($ok)->toBe(1)
        ->and($rejected)->toBe(1)
        ->and(Invoice::query()->count())->toBe(1)
        ->and(Invoice::query()->first()->lines)->toHaveCount(2);
});
