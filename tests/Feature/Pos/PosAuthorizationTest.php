<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Payment;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Pos\Livewire\PosScreen;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Database\Seeders\ScreenshotSeeder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Phase 2C final review regressions: POS payment authorization
 * (billing.charge), branch ownership on every financial path,
 * and customer-state clearing when reopening an invoice.
 * Denied attempts must leave financial records unchanged.
 */
function paWorld(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    $branch = Branch::where('slug', 'main')->firstOrFail();
    $otherBranch = Branch::where('slug', 'banani')->firstOrFail();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);

    $category = Category::withoutTenantScope()->create([
        'tenant_id' => $tenant->id, 'name_en' => 'PA Category', 'name_bn' => 'PA',
        'slug' => 'pa-category-'.Str::lower(Str::random(6)),
    ]);
    $dish = Product::withoutTenantScope()->create([
        'tenant_id' => $tenant->id, 'category_id' => $category->id,
        'name_en' => 'PA Dish', 'name_bn' => 'PA Dish', 'price_minor' => 30000, 'station' => 'kitchen',
    ]);

    return [$tenant, $branch, $otherBranch, $dish];
}

function paActAs(Tenant $tenant, string $role, ?Branch $assignedBranch, Branch $operatingBranch): TenantMembership
{
    $membership = TenantMembership::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::create([
            'name' => 'PA '.$role, 'email' => 'pa-'.$role.'-'.Str::random(6).'@test.local', 'password' => 'password',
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

function paInvoice(Branch $branch, Product $dish): Invoice
{
    $table = DiningTable::create([
        'tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id, 'name' => 'PA'.Str::random(4),
    ]);
    $session = app(TableSessionActions::class)->open($table, 2, null);
    app(PlaceOrder::class)->execute($branch, [['product_id' => $dish->id, 'qty' => 1]], (string) Str::uuid(), $session);

    return app(BillingActions::class)->issueForSession($session);
}

test('waiter cannot collect payment or issue invoices at the POS', function () {
    [$tenant, $branch, , $dish] = paWorld();
    $invoice = paInvoice($branch, $dish);
    $balanceBefore = $invoice->balance_minor_cache;
    $paymentsBefore = Payment::query()->count();
    $invoicesBefore = Invoice::query()->count();

    paActAs($tenant, 'waiter', $branch, $branch);

    $component = Livewire::test(PosScreen::class);
    // Billing controls are hidden for waiters.
    $component->assertSee('Billing and payment are handled by a cashier')
        ->assertDontSee('Take payment')
        ->assertDontSee('Issue invoice');

    // Server-side: pay() is a hard denial before any state change.
    // (Set on the instance directly: render() would already null
    // a tampered invoiceId for users without billing.view.)
    $component->instance()->invoiceId = $invoice->id;
    expect(fn () => $component->instance()->pay())->toThrow(HttpException::class);
    expect(fn () => $component->instance()->bill())->toThrow(HttpException::class);
    expect(fn () => $component->instance()->selectInvoice($invoice->id))->toThrow(HttpException::class);

    expect(Payment::query()->count())->toBe($paymentsBefore)
        ->and($invoice->fresh()->balance_minor_cache)->toBe($balanceBefore)
        ->and($invoice->fresh()->status)->toBe('issued')
        ->and(Invoice::query()->count())->toBe($invoicesBefore);
});

test('authorized cashier can bill and collect payment at the POS', function () {
    [$tenant, $branch, , $dish] = paWorld();
    paActAs($tenant, 'cashier', $branch, $branch);
    $table = DiningTable::create([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'PA-Cashier',
    ]);

    Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->call('addProduct', $dish->id)
        ->call('placeOrder')
        ->assertSee('fired to kitchen')
        ->call('bill')
        ->assertSee('Invoice #')
        ->set('tendered', '300')
        ->call('pay')
        ->assertSee('Paid.');

    $invoice = Invoice::query()->firstOrFail();
    expect($invoice->status)->toBe('paid')
        ->and($invoice->balance_minor_cache)->toBe(0);
});

test('branch-assigned cashier cannot access or settle another branch invoice', function () {
    [$tenant, $branch, $otherBranch, $dish] = paWorld();
    $foreignInvoice = paInvoice($otherBranch, $dish);
    $foreignTable = DiningTable::create([
        'tenant_id' => $tenant->id, 'branch_id' => $otherBranch->id, 'name' => 'PA-Foreign',
    ]);
    $paymentsBefore = Payment::query()->count();

    paActAs($tenant, 'cashier', $branch, $branch);

    $component = Livewire::test(PosScreen::class);
    expect(fn () => $component->instance()->selectInvoice($foreignInvoice->id))->toThrow(HttpException::class);
    expect(fn () => $component->instance()->selectTable($foreignTable->id))->toThrow(HttpException::class);

    $component->instance()->invoiceId = $foreignInvoice->id;
    expect(fn () => $component->instance()->pay())->toThrow(HttpException::class);

    // The billing engine itself rejects cross-branch allocations.
    expect(fn () => app(BillingActions::class)->recordPayment(
        $branch, 'cash', $foreignInvoice->balance_minor_cache,
        [$foreignInvoice->id => $foreignInvoice->balance_minor_cache],
        (string) Str::uuid(), null, $foreignInvoice->balance_minor_cache,
    ))->toThrow(ValidationException::class);

    expect(Payment::query()->count())->toBe($paymentsBefore)
        ->and($foreignInvoice->fresh()->balance_minor_cache)->toBe($foreignInvoice->balance_minor_cache)
        ->and($foreignInvoice->fresh()->status)->toBe('issued');
});

test('unassigned manager switching to another branch table moves the operating branch with it', function () {
    [$tenant, $branch, $otherBranch, $dish] = paWorld();
    $foreignInvoice = paInvoice($otherBranch, $dish);
    paActAs($tenant, 'manager', null, $branch);

    Livewire::test(PosScreen::class)
        ->call('selectInvoice', $foreignInvoice->id)
        ->assertSet('invoiceId', $foreignInvoice->id);

    expect(app(TenantContext::class)->branch()?->id)->toBe($otherBranch->id);
});

test('reopening another invoice clears the previous customer loyalty state', function () {
    [$tenant, $branch, , $dish] = paWorld();
    $invoice = paInvoice($branch, $dish);
    paActAs($tenant, 'cashier', $branch, $branch);

    Livewire::test(PosScreen::class)
        ->set('customerPhone', '01712345678')
        ->set('loyaltyPoints', '200')
        ->call('selectInvoice', $invoice->id)
        ->assertSet('customerPhone', '')
        ->assertSet('loyaltyPoints', '')
        ->assertSet('invoiceId', $invoice->id);
});
