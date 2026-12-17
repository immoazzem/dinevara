<?php

namespace Database\Seeders;

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Actions\CashActions;
use App\Modules\Billing\Models\CashRegister;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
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

        $register = CashRegister::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'Counter']);
        app(CashActions::class)->openRegister($register, 100000, null);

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
