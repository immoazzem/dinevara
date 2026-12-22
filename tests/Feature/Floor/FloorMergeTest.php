<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Livewire\FloorPlan;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\ScreenshotSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Floor-plan merge interface (Phase 2B corrective pass): merging
 * from the plan preserves orders, kitchen tickets and billing on
 * the target session.
 */
function floorMergeWorld(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    $membership = TenantMembership::withoutTenantScope()->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->firstOrFail();
    app(TenantContext::class)->set($tenant);
    app(TenantContext::class)->setMembership($membership);
    app(TenantContext::class)->setBranch($membership->branch ?? Branch::withoutTenantScope()->where('tenant_id', $tenant->id)->where('slug', 'main')->firstOrFail());
    test()->actingAs($owner);

    $kacchi = Product::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();
    $t1 = DiningTable::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name', 'T1')->orderBy('id')->firstOrFail();
    $t2 = DiningTable::withoutTenantScope()->where('tenant_id', $tenant->id)->where('name', 'T2')->orderBy('id')->firstOrFail();

    $s1 = app(TableSessionActions::class)->open($t1, 2, $membership, 'staff');
    $o1 = app(PlaceOrder::class)->execute($t1->branch, [['product_id' => $kacchi->id, 'qty' => 1]], (string) Str::uuid(), $s1, $membership, 'pos');
    $s2 = app(TableSessionActions::class)->open($t2, 2, $membership, 'staff');
    $o2 = app(PlaceOrder::class)->execute($t2->branch, [['product_id' => $kacchi->id, 'qty' => 2]], (string) Str::uuid(), $s2, $membership, 'pos');

    return [$t1, $t2, $s1, $s2, $o1, $o2];
}

test('floor plan merge moves orders and tickets to the target session', function () {
    [$t1, $t2, $s1, $s2, $o1, $o2] = floorMergeWorld();

    Livewire::test(FloorPlan::class)
        ->call('selectTable', $t1->id)
        ->set('mergeToId', $t2->id)
        ->call('mergeSession')
        ->assertSee('Sessions merged.');

    expect($o1->fresh()->table_session_id)->toBe($s2->id)
        ->and($o1->fresh()->kitchenTickets->first()->table_session_id)->toBe($s2->id)
        ->and($s1->fresh()->status)->toBe('closed')
        ->and($s1->fresh()->wasMergedOut())->toBeTrue()
        ->and($s2->fresh()->orders()->count())->toBe(2)
        ->and($s2->fresh()->guest_count)->toBe(4);
});

test('floor plan actions reject tables outside the branch scope', function () {
    [$t1, $t2] = floorMergeWorld();
    $banani = DiningTable::withoutTenantScope()->where('name', 'T1')->orderByDesc('id')->firstOrFail();

    // Call through the component instance: Livewire's testable
    // assertNotFound() reads the last HTTP response, which is
    // intermittently null when findOrFail aborts during an
    // update request (CI run #312, PHP 8.6: "Call to a member
    // function assertSuccessful() on null"). The instance call
    // asserts the same branch-scope rejection deterministically,
    // and that no table was selected.
    $component = Livewire::test(FloorPlan::class)->instance();
    expect(fn () => $component->selectTable($banani->id))
        ->toThrow(ModelNotFoundException::class)
        ->and($component->selectedTableId)->toBeNull();
});

test('floor plan requires the floor.session ability', function () {
    [$t1] = floorMergeWorld();
    $kitchen = User::where('email', 'kitchen@dhaka-darbar.test')->firstOrFail();
    $membership = TenantMembership::withoutTenantScope()->where('user_id', $kitchen->id)->firstOrFail();
    app(TenantContext::class)->setMembership($membership);
    $this->actingAs($kitchen);

    // Same deterministic instance-call pattern as the
    // branch-scope test: assertForbidden() on the testable
    // depends on last-response state that abort(403) during an
    // update does not reliably populate.
    $component = Livewire::test(FloorPlan::class)->instance();
    try {
        $component->selectTable($t1->id);
        $this->fail('Expected a 403 abort for the kitchen role.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403);
    }
    expect($component->selectedTableId)->toBeNull();
});

test('merge is rejected when either session has an unpaid invoice', function () {
    [$t1, $t2, $s1, $s2] = floorMergeWorld();
    $invoice = app(BillingActions::class)->issueForSession($s1->fresh());

    expect(fn () => app(TableSessionActions::class)->merge($s1->fresh(), $s2->fresh(), null))
        ->toThrow(ValidationException::class, 'Sessions with issued invoices cannot be merged');

    // Nothing moved and the balance is intact — no bypass.
    expect($s1->fresh()->status)->not->toBe('closed')
        ->and($invoice->fresh()->table_session_id)->toBe($s1->id)
        ->and($invoice->fresh()->balance_minor_cache)->toBe($invoice->total_minor);
});

test('merge is rejected with partially paid and with paid invoices', function () {
    [$t1, $t2, $s1, $s2] = floorMergeWorld();
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($s2->fresh());

    $billing->recordPayment($t2->branch, 'cash', 10000, [$invoice->id => 10000], (string) Str::uuid(), null, 10000);
    expect($invoice->fresh()->balance_minor_cache)->toBeGreaterThan(0)
        ->and(fn () => app(TableSessionActions::class)->merge($s1->fresh(), $s2->fresh(), null))
        ->toThrow(ValidationException::class, 'Sessions with issued invoices cannot be merged');

    $remaining = $invoice->fresh()->balance_minor_cache;
    $billing->recordPayment($t2->branch, 'cash', $remaining, [$invoice->id => $remaining], (string) Str::uuid(), null, $remaining);
    expect($invoice->fresh()->status)->toBe('paid')
        ->and(fn () => app(TableSessionActions::class)->merge($s1->fresh(), $s2->fresh(), null))
        ->toThrow(ValidationException::class, 'Sessions with issued invoices cannot be merged')
        ->and($invoice->fresh()->table_session_id)->toBe($s2->id);
});

test('merge proceeds when the only invoice is voided', function () {
    [$t1, $t2, $s1, $s2, $o1] = floorMergeWorld();
    $membership = TenantMembership::withoutTenantScope()
        ->where('tenant_id', $s1->tenant_id)
        ->where('role', 'owner')
        ->firstOrFail();
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($s1->fresh());
    $billing->voidInvoice($invoice, 'Wrong table', $membership);

    $merged = app(TableSessionActions::class)->merge($s1->fresh(), $s2->fresh(), $membership);

    expect($merged->id)->toBe($s2->id)
        ->and($o1->fresh()->table_session_id)->toBe($s2->id)
        ->and($invoice->fresh()->table_session_id)->toBe($s1->id)
        ->and($invoice->fresh()->status)->toBe('voided');
});
