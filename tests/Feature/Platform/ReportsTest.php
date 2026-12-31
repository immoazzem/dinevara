<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Payment;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\RolePermissions;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Platform\Livewire\ReportsDashboard;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Platform\ReportsService;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use Carbon\Carbon;
use Database\Seeders\ScreenshotSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * P2C-05: reports aggregate issued financial records correctly,
 * exclude voided invoices, export CSV, and stay role-gated.
 */
function reportsWorld(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    $branch = Branch::where('slug', 'main')->firstOrFail();
    $kacchi = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name_en', 'Mutton Kacchi Biryani')->firstOrFail();
    $biryani = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name_en', 'Chicken Biryani')->firstOrFail();

    // Two paid orders today at different hours + one voided invoice.
    $o1 = app(PlaceOrder::class)->execute($branch, [['product_id' => $kacchi->id, 'qty' => 2]], (string) Str::uuid(), null, null, 'pos');
    $o1->forceFill(['placed_at' => Carbon::now('Asia/Dhaka')->setTime(13, 15)->utc()])->save();
    $i1 = app(BillingActions::class)->issueForOrder($o1);
    app(BillingActions::class)->recordPayment($branch, 'cash', $i1->balance_minor_cache, [$i1->id => $i1->balance_minor_cache], (string) Str::uuid(), null, $i1->balance_minor_cache);

    $o2 = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1], ['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), null, null, 'online', 'takeaway');
    $o2->forceFill(['placed_at' => Carbon::now('Asia/Dhaka')->setTime(20, 5)->utc()])->save();
    $i2 = app(BillingActions::class)->issueForOrder($o2);

    $o3 = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 5]], (string) Str::uuid(), null, null, 'pos');
    $i3 = app(BillingActions::class)->issueForOrder($o3);
    $actor = TenantMembership::query()->where('tenant_id', $tenant->id)->firstOrFail();
    app(BillingActions::class)->voidInvoice($i3, 'test', $actor);

    return [$tenant, $branch, $kacchi, $biryani, $i1, $i2];
}

test('dashboard and financial report exclude voided invoices', function () {
    [$tenant, $branch, $kacchi, $biryani, $i1, $i2] = reportsWorld();
    $service = app(ReportsService::class);
    $today = BusinessDate::forBranch($branch);

    // Seeded demo invoices may already exist today; compute the
    // expectation from the database and prove the voided invoice
    // is excluded.
    $all = Invoice::query()->where('branch_id', $branch->id)->whereDate('business_date', $today)->get();
    $expectedGross = (int) $all->where('status', '!=', 'voided')->sum('total_minor');
    $expectedPaid = (int) $all->where('status', '!=', 'voided')->sum('paid_minor_cache');

    $dash = $service->dashboard($branch, Carbon::parse($today));
    expect($dash)->toHaveKeys(['credit_applied_minor', 'written_off_minor'])
        ->and($dash['credit_applied_minor'])->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($dash['written_off_minor'])->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($dash['gross_minor'])->toBe($expectedGross)
        ->and($dash['paid_minor'])->toBe($expectedPaid)
        ->and($dash['invoice_count'])->toBe($all->where('status', '!=', 'voided')->count())
        ->and($dash['online_orders'])->toBeGreaterThanOrEqual(1)
        ->and($dash['gross_minor'])->toBeLessThan((int) $all->sum('total_minor'));

    $financial = $service->financial($branch, Carbon::parse($today), Carbon::parse($today));
    expect($financial)->toHaveCount(1)
        ->and($financial[0])->toHaveProperties(['credit_applied', 'written_off'])
        ->and($financial[0]->credit_applied)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($financial[0]->written_off)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and((int) $financial[0]->total)->toBe($expectedGross)
        ->and((int) $financial[0]->paid)->toBe($expectedPaid);
});

test('item sales, category sales and peak hours aggregate placed orders', function () {
    [$tenant, $branch, $kacchi, $biryani] = reportsWorld();
    $service = app(ReportsService::class);
    $today = Carbon::parse(BusinessDate::forBranch($branch));

    $items = $service->itemSales($branch, $today, $today);
    $kacchiRow = $items->firstWhere('name_snapshot_en', 'Mutton Kacchi Biryani');
    // Seeded orders may add kacchi lines; our three orders add 3.
    expect($kacchiRow)->not->toBeNull()
        ->and((int) $kacchiRow->qty)->toBeGreaterThanOrEqual(3);

    $categories = $service->categorySales($branch, $today, $today);
    expect($categories->sum('qty'))->toBe($items->sum('qty'));

    $peak = $service->peakHours($branch, $today, $today);
    expect($peak->firstWhere('hour', 13)->orders)->toBeGreaterThanOrEqual(1)
        ->and($peak->firstWhere('hour', 20)->orders)->toBeGreaterThanOrEqual(1);
});

test('payments report groups by method and csv export carries the numbers', function () {
    [$tenant, $branch, $kacchi, $biryani, $i1] = reportsWorld();
    $service = app(ReportsService::class);
    $today = Carbon::parse(BusinessDate::forBranch($branch));

    $payments = $service->paymentsByMethod($branch, $today, $today);
    $cash = $payments->firstWhere('method', 'cash');
    $expectedCash = (int) Payment::query()->where('branch_id', $branch->id)->whereDate('business_date', $today)->where('method', 'cash')->where('status', 'captured')->sum('amount_minor');
    expect($cash)->not->toBeNull()
        ->and((int) $cash->total)->toBe($expectedCash)
        ->and($expectedCash)->toBeGreaterThanOrEqual($i1->total_minor);

    $csv = $service->csv(['Method', 'Payments', 'Total'], $payments->map(fn ($r) => [$r->method, $r->payments, number_format($r->total / 100, 2, '.', '')]));
    expect($csv)->toContain('Method,Payments,Total')
        ->and($csv)->toContain('cash,'.$cash->payments.','.number_format($expectedCash / 100, 2, '.', ''));
});

test('reports page is restricted to reports roles', function () {
    [$tenant, $branch] = reportsWorld();
    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    test()->actingAs($owner);
    app(TenantContext::class)->set($tenant);
    app(TenantContext::class)->setMembership($owner->memberships()->where('tenant_id', $tenant->id)->firstOrFail());
    app(TenantContext::class)->setBranch($branch);

    Livewire::test(ReportsDashboard::class)
        ->assertSee('Gross sales')
        ->assertSee('Credit applied')
        ->assertSee('Written off')
        ->call('setTab', 'financial')
        ->assertSee('Credit applied')
        ->assertSee('Written off');

    $response = (new ReportsDashboard)->exportCsv('financial');
    ob_start();
    $response->sendContent();
    $financialCsv = (string) ob_get_clean();
    expect($financialCsv)->toContain('"Credit applied","Written off",Balance');

    // A cashier membership is refused at the HTTP layer.
    $cashierMembership = TenantMembership::query()->where('tenant_id', $tenant->id)->where('role', 'cashier')->first();
    expect(RolePermissions::allows($cashierMembership, 'reports.view'))->toBeFalse();
    if ($cashierMembership !== null) {
        test()->actingAs($cashierMembership->user);
        test()->get('/staff/reports')->assertForbidden();
    }
});
