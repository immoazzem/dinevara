<?php

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Actions\StockActions;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Kitchen\Models\KitchenTicketItem;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Genuine PostgreSQL races (plan 3.4): forked workers serve
 * items competing for the last batch quantity, and two workers
 * retry the same serve. Invariants: total allocated never
 * exceeds the batch, exactly one deduction per order item, no
 * negative remaining, allocation costs reconcile to the
 * preserved batch value.
 */
beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('PostgreSQL + pcntl required.');
    }
});

afterEach(function () {
    $tenantId = $GLOBALS['stock_race_tenant_id'] ?? null;
    if (! $tenantId) {
        return;
    }
    DB::commit();
    // Teardown only: the movement ledger is append-only, so
    // cleanup must bypass its guard trigger.
    DB::statement("SET session_replication_role = 'replica'");
    foreach ([
        'stock_shortages', 'stock_movements', 'stock_allocations', 'stock_deductions', 'stock_batches',
        'kitchen_ticket_items', 'kitchen_tickets', 'order_item_modifiers', 'order_items', 'order_events', 'orders',
        'modifier_recipe_effects', 'recipe_version_lines', 'recipe_versions', 'recipes', 'ingredients',
        'branch_products', 'products', 'categories', 'branches', 'tenant_memberships', 'tenant_settings',
    ] as $table) {
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
            DB::table($table)->where('tenant_id', $tenantId)->delete();
        }
    }
    DB::table('tenants')->where('id', $tenantId)->delete();
    DB::statement("SET session_replication_role = 'origin'");
    $GLOBALS['stock_race_tenant_id'] = null;
    DB::beginTransaction();
});

/** @return array<int, mixed> [tenant, branch, product, manager, rice] */
function stockRaceWorld(): array
{
    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $product = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name_en' => 'Race Biryani', 'price_minor' => 28000, 'station' => 'kitchen']);
    $manager = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'manager']);
    $recipes = app(RecipeActions::class);
    $rice = $recipes->createIngredient($manager, ['name_en' => 'Rice', 'canonical_unit' => 'g']);
    $recipe = $recipes->createRecipe($manager, $product);
    $recipes->publish($manager, $recipes->createDraft($manager, $recipe, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 600_000],
    ]));
    $GLOBALS['stock_race_tenant_id'] = $tenant->id;

    return [$tenant, $branch, $product, $manager, $rice];
}

/** Place + ready an order; returns its kitchen ticket item id. */
function stockRaceReadyItem($branch, $product): int
{
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $product->id, 'qty' => 1],
    ], (string) Str::uuid());
    $ticketItem = $order->kitchenTickets->first()->items->first();
    app(KitchenActions::class)->readyItem($ticketItem);

    return $ticketItem->id;
}

/** Fork one serve per ticket item id; return result strings. */
function stockRaceServe(array $ticketItemIds): array
{
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-stock-race-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $pids = [];
    foreach ($ticketItemIds as $i => $ticketItemId) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                DB::purge();
                DB::reconnect();
                app(KitchenActions::class)->serveItem(
                    KitchenTicketItem::withoutTenantScope()->findOrFail($ticketItemId),
                );
                $result = 'served';
            } catch (Throwable $e) {
                $result = 'error:'.$e->getMessage();
            }
            file_put_contents("{$dir}/{$i}.txt", $result);
            posix_kill(posix_getpid(), SIGKILL);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    DB::reconnect();
    DB::beginTransaction();
    $results = [];
    foreach ($ticketItemIds as $i => $ticketItemId) {
        $results[] = (string) @file_get_contents("{$dir}/{$i}.txt");
        @unlink("{$dir}/{$i}.txt");
    }
    @rmdir($dir);

    return $results;
}

test('competing serves for the last batch quantity never over-allocate (x3)', function () {
    [, $branch, $product, $manager, $rice] = stockRaceWorld();

    for ($round = 0; $round < 3; $round++) {
        // 1,000g in stock, two serves needing 600g each: one is
        // fully covered, the other gets 400g + 200g shortage.
        $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
            'quantity_milli' => 1_000_000,
            'batch_value_paisa' => 1_000,
            'source_type' => 'opening',
            'idempotency_key' => 'race-batch-'.$round,
        ]);
        $items = [stockRaceReadyItem($branch, $product), stockRaceReadyItem($branch, $product)];

        $results = stockRaceServe($items);

        expect($results)->toBe(['served', 'served'])
            ->and((int) DB::table('stock_allocations')->where('batch_id', $batch->id)->sum('quantity_milli'))
            ->toBe(1_000_000)
            ->and((int) DB::table('stock_allocations')->where('batch_id', $batch->id)->sum('cost_paisa'))
            ->toBe(1_000)
            ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))
            ->toBe(0)
            ->and(DB::table('stock_shortages')->where('quantity_milli', 200_000)->count())
            ->toBe($round + 1)
            ->and(DB::table('stock_deductions')->count())->toBe(($round + 1) * 2);
    }
});

test('concurrent retry of the same serve deducts exactly once', function () {
    [, $branch, $product, $manager, $rice] = stockRaceWorld();
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 5_000_000,
        'batch_value_paisa' => 5_000,
        'source_type' => 'opening',
        'idempotency_key' => 'race-retry-batch',
    ]);
    $item = stockRaceReadyItem($branch, $product);

    $results = stockRaceServe([$item, $item]);

    expect($results)->toBe(['served', 'served'])
        ->and(DB::table('stock_deductions')->count())->toBe(1)
        ->and((int) DB::table('stock_allocations')->sum('quantity_milli'))->toBe(600_000)
        ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))
        ->toBe(4_400_000);
});
