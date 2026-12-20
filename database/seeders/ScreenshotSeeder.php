<?php

namespace Database\Seeders;

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Actions\CashActions;
use App\Modules\Billing\Models\CashRegister;
use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Models\DeliveryZone;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Seeds a lived-in demo service for screenshots: foundation + menu +
 * floor, an open cash register, one order on the kitchen display and
 * one paid invoice with a printable receipt. Used by the CI
 * screenshots job only; never run in production.
 */
class ScreenshotSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([FoundationSeeder::class, MenuSeeder::class, FloorSeeder::class, CmsDemoSeeder::class]);

        $tenant = Tenant::query()->where('slug', 'dhaka-darbar')->firstOrFail();
        $branch = Branch::query()->where('tenant_id', $tenant->id)->where('slug', 'main')->firstOrFail();
        app(TenantContext::class)->set($tenant);
        app(TenantContext::class)->setBranch($branch);

        // Realistic billing configuration for evidence: 5%
        // service charge and 5% VAT included in prices, so
        // receipts and the tracking breakdown show every
        // financial component.
        app(TenantSettings::class)->set('billing.service_charge_bp', 500);
        app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
        app(TenantSettings::class)->set('billing.vat_mode', 'inclusive');

        $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Counter']);
        $ownerMembership = TenantMembership::withoutTenantScope()
            ->where('tenant_id', $tenant->id)->where('role', 'owner')->firstOrFail();
        app(CashActions::class)->openRegister($register, 100000, $ownerMembership);

        // Demo delivery zones (P2C-02) + a demo customer account.
        foreach ([
            ['Dhanmondi', 'ধানমন্ডি', 6000, 30000],
            ['Gulshan', 'গুলশান', 8000, 50000],
            ['Mirpur', 'মিরপুর', 7000, 40000],
        ] as $i => [$en, $bn, $fee, $min]) {
            DeliveryZone::create([
                'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
                'name_en' => $en, 'name_bn' => $bn,
                'fee_minor' => $fee, 'min_order_minor' => $min, 'sort_order' => $i,
            ]);
        }
        $demoCustomer = Customer::create([
            'tenant_id' => $tenant->id, 'name' => 'Demo Customer', 'phone' => '+8801700000000',
        ]);
        $demoCustomer->addresses()->create([
            'tenant_id' => $tenant->id, 'label' => 'Home',
            'address' => 'House 12, Road 5, Dhanmondi', 'zone' => 'Dhanmondi', 'is_default' => true,
        ]);

        $biryani = Product::query()->where('name_en', 'Chicken Biryani')->firstOrFail();
        $kacchi = Product::query()->where('name_en', 'Mutton Kacchi Biryani')->firstOrFail();
        $egg = Modifier::query()->where('name_en', 'Extra egg')->first();

        // Table T3: order fired to kitchen (visible on KDS + KOT).
        $t3 = DiningTable::query()->where('branch_id', $branch->id)->where('name', 'T3')->firstOrFail();
        $session3 = app(TableSessionActions::class)->open($t3, 4, null);
        app(PlaceOrder::class)->execute($branch, [
            ['product_id' => $biryani->id, 'qty' => 2, 'modifiers' => []],
            ['product_id' => $kacchi->id, 'qty' => 1, 'modifiers' => $egg ? [$egg->id] : []],
        ], (string) Str::uuid(), $session3);

        // Table T5: billed and paid (receipt reprint + Z-report content).
        $t5 = DiningTable::query()->where('branch_id', $branch->id)->where('name', 'T5')->firstOrFail();
        $session5 = app(TableSessionActions::class)->open($t5, 2, null);
        app(PlaceOrder::class)->execute($branch, [
            ['product_id' => $kacchi->id, 'qty' => 1, 'modifiers' => $egg ? [$egg->id] : [], 'note' => 'Less spicy'],
        ], (string) Str::uuid(), $session5);
        app(TableSessionActions::class)->requestBill($session5, null);
        $invoice = app(BillingActions::class)->issueForSession($session5->fresh());
        app(BillingActions::class)->recordPayment($branch, 'cash', $invoice->total_minor, [$invoice->id => $invoice->total_minor], (string) Str::uuid(), null, 60000);
    }
}
