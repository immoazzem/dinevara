<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Livewire\FloorPlan;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\OrderActions;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Models\Order;
use App\Modules\Pos\Livewire\PosScreen;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * V1 release corrective (2026-12-22): normal session closure
 * requires complete financial coverage — every chargeable,
 * non-voided item covered by valid invoice lines — not merely
 * the absence of unpaid invoices.
 */
function serveAllItems(Order $order): void
{
    foreach ($order->kitchenTickets as $ticket) {
        foreach ($ticket->items as $ticketItem) {
            app(KitchenActions::class)->startItem($ticketItem);
            app(KitchenActions::class)->readyItem($ticketItem->fresh());
            app(KitchenActions::class)->serveItem($ticketItem->fresh());
        }
    }
}

function payInvoiceFully($branch, $invoice): void
{
    app(BillingActions::class)->recordPayment(
        $branch, 'cash', $invoice->total_minor,
        [$invoice->id => $invoice->total_minor], (string) Str::uuid(),
    );
}

function coverageMembership($tenant, $branch, string $role): TenantMembership
{
    return TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create(['name' => ucfirst($role), 'email' => $role.'-'.Str::random(6).'@test.local', 'password' => 'password'])->id,
        'role' => $role,
        'status' => 'active',
        'branch_id' => $branch->id,
    ]);
}

test('served but uninvoiced items block normal closure', function () {
    [, $branch, $biryani, , $session] = billingWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);

    expect($session->fresh()->hasUnpaidInvoices())->toBeFalse()
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeFalse()
        ->and(fn () => app(TableSessionActions::class)->close($session->fresh(), null))
        ->toThrow(ValidationException::class, 'uninvoiced chargeable items')
        ->and($session->fresh()->status)->not->toBe('closed');
});

test('partial invoicing blocks closure until the remainder is invoiced and paid', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $first = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($first);
    $invoice = app(BillingActions::class)->issueForSession($session);
    payInvoiceFully($branch, $invoice);

    // A second order arrives after the first bill was settled.
    $second = app(PlaceOrder::class)->execute($branch, [['product_id' => $kebab->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh());
    serveAllItems($second);

    expect(fn () => app(TableSessionActions::class)->close($session->fresh(), null))
        ->toThrow(ValidationException::class, 'uninvoiced chargeable items');

    $remainder = app(BillingActions::class)->issueForSession($session->fresh());
    payInvoiceFully($branch, $remainder);

    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

test('even split fully paid allows closure; one unpaid share blocks it', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 2],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    serveAllItems($order);

    $invoices = app(BillingActions::class)->splitEvenly($session, 3, discountBp: 1000);
    expect($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    payInvoiceFully($branch, $invoices[0]);
    payInvoiceFully($branch, $invoices[1]);
    expect(fn () => app(TableSessionActions::class)->close($session->fresh(), null))
        ->toThrow(ValidationException::class, 'unpaid invoices');

    payInvoiceFully($branch, $invoices[2]);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

test('item split fully paid allows closure', function () {
    [, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    serveAllItems($order);
    [$itemA, $itemB] = $order->items->all();

    $invoices = app(BillingActions::class)->splitByItems($session, [[$itemA->id], [$itemB->id]]);
    expect($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    foreach ($invoices as $invoice) {
        payInvoiceFully($branch, $invoice);
    }
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

test('a voided invoice does not satisfy coverage for still-chargeable items', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);

    $invoice = app(BillingActions::class)->issueForSession($session);
    app(BillingActions::class)->voidInvoice($invoice, 'Wrong bill', coverageMembership($tenant, $branch, 'manager'));

    expect($session->fresh()->hasUnpaidInvoices())->toBeFalse()
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeFalse()
        ->and(fn () => app(TableSessionActions::class)->close($session->fresh(), null))
        ->toThrow(ValidationException::class, 'uninvoiced chargeable items');

    // Re-issuing covers the item again.
    $reissued = app(BillingActions::class)->issueForSession($session->fresh());
    payInvoiceFully($branch, $reissued);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

test('voiding one even-split share uncovers its portion and blocks closure', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);

    $invoices = app(BillingActions::class)->splitEvenly($session, 2);
    payInvoiceFully($branch, $invoices[0]);
    app(BillingActions::class)->voidInvoice($invoices[1], 'Guest left', coverageMembership($tenant, $branch, 'manager'));

    expect($session->fresh()->uncoveredChargeableItems())->toHaveCount(1)
        ->and(fn () => app(TableSessionActions::class)->close($session->fresh(), null))
        ->toThrow(ValidationException::class, 'uninvoiced chargeable items');
});

test('empty, cancelled-order and zero-price sessions close normally', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();

    // Empty session.
    expect(app(TableSessionActions::class)->close($session, null)->status)->toBe('closed');

    // Cancelled order: items are not chargeable.
    $table2 = DiningTable::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'T2']);
    $session2 = app(TableSessionActions::class)->open($table2, 2, null);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session2);
    app(OrderActions::class)->cancel($order, $order->version, 'Guest changed mind');
    expect(app(TableSessionActions::class)->close($session2->fresh(), null)->status)->toBe('closed');

    // Zero-price (complimentary-equivalent) item needs no invoice.
    $free = Product::factory()->create([
        'tenant_id' => $tenant->id,
        'category_id' => Category::factory()->create(['tenant_id' => $tenant->id])->id,
        'name_en' => 'Complimentary Tea', 'price_minor' => 0, 'station' => 'kitchen',
    ]);
    $table3 = DiningTable::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'T3']);
    $session3 = app(TableSessionActions::class)->open($table3, 2, null);
    $freeOrder = app(PlaceOrder::class)->execute($branch, [['product_id' => $free->id, 'qty' => 1]], (string) Str::uuid(), $session3);
    serveAllItems($freeOrder);
    expect(app(TableSessionActions::class)->close($session3->fresh(), null)->status)->toBe('closed');
});

test('manager override needs a reason and records an audit event; cashier cannot override', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);

    $cashier = coverageMembership($tenant, $branch, 'cashier');
    $manager = coverageMembership($tenant, $branch, 'manager');
    $actions = app(TableSessionActions::class);

    expect(fn () => $actions->close($session->fresh(), $cashier, managerOverride: true, overrideReason: 'Walkout'))
        ->toThrow(ValidationException::class, 'Only a manager or owner')
        ->and(fn () => $actions->close($session->fresh(), $manager, managerOverride: true))
        ->toThrow(ValidationException::class, 'requires a reason')
        ->and(fn () => $actions->close($session->fresh(), $manager, managerOverride: true, overrideReason: '   '))
        ->toThrow(ValidationException::class, 'requires a reason')
        ->and($session->fresh()->status)->not->toBe('closed');

    $closed = $actions->close($session->fresh(), $manager, managerOverride: true, overrideReason: 'Guest walked out; owner approved write-off');
    expect($closed->status)->toBe('closed');

    $event = $closed->events()->where('event', 'closed')->firstOrFail();
    expect($event->actor_membership_id)->toBe($manager->id)
        ->and($event->meta['manager_override'])->toBeTrue()
        ->and($event->meta['override_reason'])->toBe('Guest walked out; owner approved write-off')
        ->and($event->meta['uncovered_items'])->toHaveCount(1)
        ->and($event->meta['uncovered_items'][0]['uncovered_minor'])->toBe(28000);
});

test('every closure path is guarded: POS close, POS pay auto-close and floor plan close', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    app(TenantContext::class)->setBranch($branch);
    $table = $session->table()->firstOrFail();

    // Two orders; only the first gets invoiced and paid.
    $first = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $second = app(PlaceOrder::class)->execute($branch, [['product_id' => $kebab->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($first);
    serveAllItems($second);
    $invoice = app(BillingActions::class)->issueForOrder($first);

    // POS pay auto-close must not close over the uninvoiced kebab.
    $pos = Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->call('selectInvoice', $invoice->id)
        ->set('tendered', '280')
        ->call('pay')
        ->assertSee('not invoiced yet');
    expect($session->fresh()->status)->not->toBe('closed');

    // POS explicit close is blocked with the coverage message.
    $pos->call('closeTable')->assertSee('uninvoiced chargeable items');
    expect($session->fresh()->status)->not->toBe('closed');

    // Floor plan close is blocked too.
    Livewire::test(FloorPlan::class)
        ->call('selectTable', $table->id)
        ->call('closeSession')
        ->assertSee('uninvoiced chargeable items');
    expect($session->fresh()->status)->not->toBe('closed')
        ->and($table->fresh()->status_cache)->toBe('occupied');
});
