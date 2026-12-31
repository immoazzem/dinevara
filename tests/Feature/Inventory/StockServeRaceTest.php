<?php

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Inventory\Actions\StockActions;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\Recipe;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockShortage;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Kitchen\Models\KitchenTicketItem;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Purchasing\Models\GoodsReceiptLine;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierCreditLedgerEntry;
use App\Modules\Reports\FoodCostReportService;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Genuine PostgreSQL races (plan 3.4): forked workers serve
 * items competing for the last batch quantity, and two workers
 * retry the same serve. Contention is proven with
 * pg_blocking_pids while a lock-holder stalls the first serve,
 * so neither race can pass as sequential execution. Invariants: total allocated never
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
        'domain_event_outbox', 'food_cost_period_closes', 'cost_snapshots', 'supplier_returns', 'purchase_price_history', 'supplier_credit_ledger', 'goods_receipt_lines', 'goods_receipts', 'purchase_order_lines', 'purchase_orders', 'suppliers', 'stock_transfer_allocations', 'stock_transfer_lines', 'stock_transfers', 'stock_alerts', 'branch_ingredient_reorder_points', 'stock_count_lines', 'stock_counts', 'stock_idempotency_keys', 'stock_shortages', 'stock_movements', 'stock_allocations', 'stock_deductions', 'stock_batches',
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

/**
 * Fork one serve per ticket item id while a lock-holder holds
 * the batch row lock. Returns [result strings, blocked flags]:
 * each serve must be proven lock-blocked via pg_blocking_pids
 * before the holder releases, so the race is genuine
 * contention, not two sequential serves that happen to fork.
 */
function stockRaceServeBlocked(array $ticketItemIds, int $batchId): array
{
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-stock-race-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', stockRaceLockHolder($dir, $batchId));
    $serves = [];
    foreach ($ticketItemIds as $i => $ticketItemId) {
        $serves[$i] = stockRaceChild($dir, "serve{$i}", function () use ($ticketItemId) {
            app(KitchenActions::class)->serveItem(
                KitchenTicketItem::withoutTenantScope()->findOrFail($ticketItemId),
            );
        });
    }
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    $blocked = [];
    foreach ($ticketItemIds as $i => $ticketItemId) {
        touch("{$dir}/serve{$i}.go");
        // Serve 0 blocks on the held batch lock; serve 1 then
        // blocks behind serve 0 (ingredient gate / order lock).
        $blocked[] = stockRaceWaitBlocked($dir, "serve{$i}");
    }
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    foreach ($serves as $pid) {
        pcntl_waitpid($pid, $status);
    }
    $results = [];
    foreach ($ticketItemIds as $i => $ticketItemId) {
        $results[] = (string) @file_get_contents("{$dir}/serve{$i}.txt");
    }
    DB::beginTransaction();

    return [$results, $blocked];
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

        [$results, $blocked] = stockRaceServeBlocked($items, $batch->id);

        expect($blocked)->toBe([true, true])
            ->and($results)->toBe(['done', 'done'])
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

    [$results, $blocked] = stockRaceServeBlocked([$item, $item], $batch->id);

    expect($blocked)->toBe([true, true])
        ->and($results)->toBe(['done', 'done'])
        ->and(DB::table('stock_deductions')->count())->toBe(1)
        ->and((int) DB::table('stock_allocations')->sum('quantity_milli'))->toBe(600_000)
        ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))
        ->toBe(4_400_000);
});

/** Fork a child running $fn on its own connection; writes backend pid + result files. */

/**
 * Fork a child running $fn on its own connection once the
 * parent touches "{$name}.go". All children are forked while
 * the parent is disconnected, so no child inherits (and on
 * purge, terminates) the parent's backend socket; the parent
 * reconnects afterwards to poll pg_blocking_pids.
 */
function stockRaceChild(string $dir, string $name, callable $fn): int
{
    $pid = pcntl_fork();
    if ($pid === 0) {
        try {
            DB::purge();
            DB::reconnect();
            file_put_contents("{$dir}/{$name}.pid", (string) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
            stockRaceWaitFile("{$dir}/{$name}.go");
            $fn();
            $result = 'done';
        } catch (Throwable $e) {
            $result = 'error:'.$e->getMessage();
        }
        file_put_contents("{$dir}/{$name}.txt", $result);
        posix_kill(posix_getpid(), SIGKILL);
    }

    return $pid;
}

function stockRaceWaitFile(string $path, int $timeoutSeconds = 30): bool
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

/** Child body: hold a batch row lock until the release file appears. */
function stockRaceLockHolder(string $dir, int $batchId, string $table = 'stock_batches'): callable
{
    return function () use ($dir, $batchId, $table) {
        DB::beginTransaction();
        DB::table($table)->where('id', $batchId)->lockForUpdate()->first();
        file_put_contents("{$dir}/locked", '1');
        stockRaceWaitFile("{$dir}/release");
        DB::commit();
    };
}

/** Wait until the named child's backend is blocked by another transaction. */
function stockRaceWaitBlocked(string $dir, string $name, int $timeoutSeconds = 10): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    while (microtime(true) < $deadline) {
        $backendPid = @file_get_contents("{$dir}/{$name}.pid");
        if ($backendPid !== false && $backendPid !== '') {
            $row = DB::selectOne('SELECT cardinality(pg_blocking_pids(?)) AS blockers', [(int) $backendPid]);
            if ((int) $row->blockers > 0) {
                return true;
            }
        }
        if (file_exists("{$dir}/{$name}.txt")) {
            return false;
        }
        usleep(50_000);
    }

    return false;
}

test('batch expiring while serve waits for its lock is not consumed', function () {
    [, $branch, $product, $manager, $rice] = stockRaceWorld();
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 1_000_000,
        'batch_value_paisa' => 1_000,
        'source_type' => 'opening',
        'idempotency_key' => 'expiry-race-batch',
        'expires_at' => now()->addSeconds(4)->toIso8601String(),
    ]);
    $itemId = stockRaceReadyItem($branch, $product);

    // A lock-holder stalls the serve's candidate query (with
    // its pre-lock expiry cutoff); the batch expires during
    // the wait and must be re-checked after the lock is
    // granted, not consumed on the stale cutoff.
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-stock-expiry-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', stockRaceLockHolder($dir, $batch->id));
    $serve = stockRaceChild($dir, 'serve', function () use ($itemId) {
        app(KitchenActions::class)->serveItem(
            KitchenTicketItem::withoutTenantScope()->findOrFail($itemId),
        );
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/serve.go");
    $blocked = stockRaceWaitBlocked($dir, 'serve');
    sleep(5); // expiry passes while serve is lock-blocked
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($serve, $status);
    $result = (string) @file_get_contents("{$dir}/serve.txt");
    DB::beginTransaction();

    expect($blocked)->toBeTrue()
        ->and($result)->toBe('done')
        ->and(DB::table('stock_allocations')->where('batch_id', $batch->id)->count())->toBe(0)
        ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))->toBe(1_000_000)
        ->and(DB::table('stock_shortages')->where('quantity_milli', 600_000)->count())->toBe(1);
});

test('receipt cannot interleave a multi-ingredient serve decision', function () {
    [, $branch, $product, $manager, $rice] = stockRaceWorld();
    $recipes = app(RecipeActions::class);
    $egg = $recipes->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $recipe = Recipe::query()->where('product_id', $product->id)->firstOrFail();
    $recipes->publish($manager, $recipes->createDraft($manager, $recipe, [
        ['ingredient_id' => $rice->id, 'quantity_milli' => 100_000],
        ['ingredient_id' => $egg->id, 'quantity_milli' => 2_000],
    ]));
    $riceBatch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 1_000_000,
        'batch_value_paisa' => 1_000,
        'source_type' => 'opening',
        'idempotency_key' => 'gate-rice-batch',
    ]);
    $itemId = stockRaceReadyItem($branch, $product);
    $managerId = $manager->id;
    $branchId = $branch->id;
    $eggId = $egg->id;

    // A lock-holder stalls the serve on the rice batch lock
    // after it has taken its canonical ingredient gates. An
    // egg receipt started now must block on the egg gate
    // (pg_blocking_pids) instead of landing mid-decision, so
    // the serve decides on one consistent snapshot: egg
    // shortage, receipt batch untouched.
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-stock-gate-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', stockRaceLockHolder($dir, $riceBatch->id));
    $serve = stockRaceChild($dir, 'serve', function () use ($itemId) {
        app(KitchenActions::class)->serveItem(
            KitchenTicketItem::withoutTenantScope()->findOrFail($itemId),
        );
    });
    $receipt = stockRaceChild($dir, 'receipt', function () use ($managerId, $branchId, $eggId) {
        app(StockActions::class)->receiveBatch(
            TenantMembership::query()->findOrFail($managerId),
            Branch::withoutTenantScope()->findOrFail($branchId),
            Ingredient::withoutTenantScope()->findOrFail($eggId),
            [
                'quantity_milli' => 10_000,
                'batch_value_paisa' => 500,
                'source_type' => 'opening',
                'idempotency_key' => 'gate-egg-batch',
            ],
        );
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/serve.go");
    $serveBlocked = stockRaceWaitBlocked($dir, 'serve');
    touch("{$dir}/receipt.go");
    $receiptBlocked = stockRaceWaitBlocked($dir, 'receipt', 5);
    $receiptDoneEarly = file_exists("{$dir}/receipt.txt");

    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($serve, $status);
    pcntl_waitpid($receipt, $status);
    $serveResult = (string) @file_get_contents("{$dir}/serve.txt");
    $receiptResult = (string) @file_get_contents("{$dir}/receipt.txt");
    DB::beginTransaction();

    $eggBatch = DB::table('stock_batches')->where('idempotency_key', 'gate-egg-batch')->first();
    expect($serveBlocked)->toBeTrue()
        ->and($receiptBlocked)->toBeTrue()
        ->and($receiptDoneEarly)->toBeFalse()
        ->and($serveResult)->toBe('done')
        ->and($receiptResult)->toBe('done')
        ->and(DB::table('stock_shortages')->where('ingredient_id', $eggId)->where('quantity_milli', 2_000)->count())->toBe(1)
        ->and($eggBatch)->not->toBeNull()
        ->and((int) $eggBatch->remaining_milli)->toBe(10_000)
        ->and((int) DB::table('stock_batches')->where('id', $riceBatch->id)->value('remaining_milli'))->toBe(900_000);
});

/**
 * Fork two competing stock writers behind a batch lock-holder;
 * both must prove pg_blocking_pids contention before release.
 *
 * @return array{0: list<string>, 1: list<bool>}
 */
function stockRaceTwoWriters(int $batchId, callable $first, callable $second, string $table = 'stock_batches'): array
{
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-stock-writers-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', stockRaceLockHolder($dir, $batchId, $table));
    $a = stockRaceChild($dir, 'a', $first);
    $b = stockRaceChild($dir, 'b', $second);
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/a.go");
    $blockedA = stockRaceWaitBlocked($dir, 'a');
    touch("{$dir}/b.go");
    $blockedB = stockRaceWaitBlocked($dir, 'b');
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($a, $status);
    pcntl_waitpid($b, $status);
    $results = [
        (string) @file_get_contents("{$dir}/a.txt"),
        (string) @file_get_contents("{$dir}/b.txt"),
    ];
    DB::beginTransaction();

    return [$results, [$blockedA, $blockedB]];
}

test('waste and serve competing for the last batch never over-consume', function () {
    [, $branch, $product, $manager, $rice] = stockRaceWorld();
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'waste-race-batch',
    ]);
    $itemId = stockRaceReadyItem($branch, $product);
    [$managerId, $branchId, $riceId] = [$manager->id, $branch->id, $rice->id];

    [$results, $blocked] = stockRaceTwoWriters($batch->id,
        function () use ($managerId, $branchId, $riceId) {
            app(StockActions::class)->recordMovement(
                TenantMembership::query()->findOrFail($managerId),
                Branch::withoutTenantScope()->findOrFail($branchId),
                Ingredient::withoutTenantScope()->findOrFail($riceId),
                ['type' => 'waste', 'quantity_milli' => 600_000, 'reason' => 'dropped', 'idempotency_key' => 'waste-race-1'],
            );
        },
        function () use ($itemId) {
            app(KitchenActions::class)->serveItem(
                KitchenTicketItem::withoutTenantScope()->findOrFail($itemId),
            );
        },
    );

    // Exactly one consumer wins the 600g: either waste posts and
    // the serve shortages, or the serve allocates and waste is
    // rejected whole. Never both, never negative.
    $wasteQty = (int) DB::table('stock_movements')->where('type', 'waste')->sum('quantity_milli');
    $allocQty = (int) DB::table('stock_allocations')->where('batch_id', $batch->id)->sum('quantity_milli');
    expect($blocked)->toBe([true, true])
        ->and($results[1])->toBe('done')
        ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))->toBe(0)
        ->and(-$wasteQty + $allocQty)->toBe(600_000)
        ->and(DB::table('stock_deductions')->count())->toBe(1);
});

test('shortage allocate-resolution and waste competing for later stock: exactly one wins', function () {
    [, $branch, $product, $manager, $rice] = stockRaceWorld();
    $itemId = stockRaceReadyItem($branch, $product);
    app(KitchenActions::class)->serveItem(
        KitchenTicketItem::withoutTenantScope()->findOrFail($itemId),
    );
    $shortageId = (int) DB::table('stock_shortages')->value('id');
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'resolve-race-batch',
    ]);
    [$managerId, $branchId, $riceId] = [$manager->id, $branch->id, $rice->id];

    [$results, $blocked] = stockRaceTwoWriters($batch->id,
        function () use ($managerId, $shortageId) {
            app(StockActions::class)->resolveShortage(
                TenantMembership::query()->findOrFail($managerId),
                StockShortage::withoutTenantScope()->findOrFail($shortageId),
                ['mode' => 'allocate', 'reason' => 'found', 'idempotency_key' => 'resolve-race-1'],
            );
        },
        function () use ($managerId, $branchId, $riceId) {
            app(StockActions::class)->recordMovement(
                TenantMembership::query()->findOrFail($managerId),
                Branch::withoutTenantScope()->findOrFail($branchId),
                Ingredient::withoutTenantScope()->findOrFail($riceId),
                ['type' => 'waste', 'quantity_milli' => 600_000, 'reason' => 'dropped', 'idempotency_key' => 'resolve-race-waste'],
            );
        },
    );

    $resolved = DB::table('stock_shortages')->where('id', $shortageId)->value('status') === 'resolved';
    $wasteQty = (int) DB::table('stock_movements')->where('type', 'waste')->sum('quantity_milli');
    expect($blocked)->toBe([true, true])
        ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))->toBe(0)
        // Exactly one winner consumed the batch.
        ->and($resolved xor ($wasteQty === -600_000))->toBeTrue()
        ->and(collect($results)->filter(fn ($r) => $r === 'done')->count())->toBe(1);
});

test('concurrent duplicate shortage resolution with the same key resolves once', function () {
    [, $branch, $product, $manager, $rice] = stockRaceWorld();
    $itemId = stockRaceReadyItem($branch, $product);
    app(KitchenActions::class)->serveItem(
        KitchenTicketItem::withoutTenantScope()->findOrFail($itemId),
    );
    $shortageId = (int) DB::table('stock_shortages')->value('id');
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'dup-resolve-batch',
    ]);
    $managerId = $manager->id;
    $resolve = function () use ($managerId, $shortageId) {
        app(StockActions::class)->resolveShortage(
            TenantMembership::query()->findOrFail($managerId),
            StockShortage::withoutTenantScope()->findOrFail($shortageId),
            ['mode' => 'allocate', 'reason' => 'found', 'idempotency_key' => 'dup-resolve-1'],
        );
    };

    [$results, $blocked] = stockRaceTwoWriters($batch->id, $resolve, $resolve);

    expect($blocked)->toBe([true, true])
        ->and($results)->toBe(['done', 'done'])
        ->and(DB::table('stock_movements')->where('type', 'shortage_resolution')->count())->toBe(1)
        ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))->toBe(0)
        ->and((int) DB::table('stock_deductions')->value('total_cost_paisa'))->toBe(6_000);
});

test('concurrent resolutions with different keys resolve exactly once', function () {
    [, $branch, $product, $manager, $rice] = stockRaceWorld();
    $itemId = stockRaceReadyItem($branch, $product);
    app(KitchenActions::class)->serveItem(KitchenTicketItem::withoutTenantScope()->findOrFail($itemId));
    $shortageId = (int) DB::table('stock_shortages')->value('id');
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'diff-resolve-batch',
    ]);
    $managerId = $manager->id;
    $make = fn (string $key) => function () use ($managerId, $shortageId, $key) {
        app(StockActions::class)->resolveShortage(
            TenantMembership::query()->findOrFail($managerId),
            StockShortage::withoutTenantScope()->findOrFail($shortageId),
            ['mode' => 'allocate', 'reason' => 'found', 'idempotency_key' => $key],
        );
    };

    [$results, $blocked] = stockRaceTwoWriters($batch->id, $make('diff-resolve-a'), $make('diff-resolve-b'));

    expect($blocked)->toBe([true, true])
        ->and(collect($results)->filter(fn ($r) => $r === 'done')->count())->toBe(1)
        ->and(DB::table('stock_movements')->where('type', 'shortage_resolution')->count())->toBe(1)
        ->and(DB::table('stock_allocations')->where('batch_id', $batch->id)->count())->toBe(1)
        ->and((int) DB::table('stock_deductions')->value('total_cost_paisa'))->toBe(6_000)
        ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))->toBe(0);
});

test('expiry sweep takes canonical ingredient gate before batch locks', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'sweep-gate-batch',
        'expires_at' => now()->addHour()->toIso8601String(),
    ]);
    DB::table('stock_batches')->where('id', $batch->id)->update(['expires_at' => now()->subHour()]);
    [$tenantId, $branchId, $riceId] = [$branch->tenant_id, $branch->id, $rice->id];

    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-sweep-gate-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', function () use ($dir, $tenantId, $branchId, $riceId) {
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["dinevara-stock:{$tenantId}:{$branchId}:{$riceId}"]);
        file_put_contents("{$dir}/locked", '1');
        stockRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $sweep = stockRaceChild($dir, 'sweep', function () use ($branchId) {
        app(StockActions::class)->markExpiredBatches(Branch::withoutTenantScope()->findOrFail($branchId));
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/sweep.go");
    $blocked = stockRaceWaitBlocked($dir, 'sweep', 5);
    $doneEarly = file_exists("{$dir}/sweep.txt");
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($sweep, $status);
    $result = (string) @file_get_contents("{$dir}/sweep.txt");
    DB::beginTransaction();

    expect($blocked)->toBeTrue()
        ->and($doneEarly)->toBeFalse()
        ->and($result)->toBe('done')
        ->and(DB::table('stock_batches')->where('id', $batch->id)->value('status'))->toBe('expired');
});

test('concurrent cross-action reuse of one tenant key: exactly one action posts', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'cross-race-seed',
    ]);
    [$managerId, $branchId, $riceId] = [$manager->id, $branch->id, $rice->id];

    [$results, $blocked] = stockRaceTwoWriters($batch->id,
        function () use ($managerId, $branchId, $riceId) {
            app(StockActions::class)->recordMovement(
                TenantMembership::query()->findOrFail($managerId),
                Branch::withoutTenantScope()->findOrFail($branchId),
                Ingredient::withoutTenantScope()->findOrFail($riceId),
                ['type' => 'waste', 'quantity_milli' => 100_000, 'reason' => 'dropped', 'idempotency_key' => 'cross-race-key'],
            );
        },
        function () use ($managerId, $branchId, $riceId) {
            app(StockActions::class)->receiveBatch(
                TenantMembership::query()->findOrFail($managerId),
                Branch::withoutTenantScope()->findOrFail($branchId),
                Ingredient::withoutTenantScope()->findOrFail($riceId),
                ['quantity_milli' => 100_000, 'batch_value_paisa' => 1_000, 'source_type' => 'opening', 'idempotency_key' => 'cross-race-key'],
            );
        },
    );

    expect($blocked)->toBe([true, true])
        ->and(collect($results)->filter(fn ($r) => $r === 'done')->count())->toBe(1)
        ->and(DB::table('stock_movements')->where('idempotency_key', 'cross-race-key')->count()
            + DB::table('stock_batches')->where('idempotency_key', 'cross-race-key')->count())->toBe(1);
});

test('expiry sweep catches a due batch whose ingredient appeared after its gate snapshot', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $riceBatch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'sweep-snapshot-rice',
        'expires_at' => now()->addHour()->toIso8601String(),
    ]);
    DB::table('stock_batches')->where('id', $riceBatch->id)->update(['expires_at' => now()->subHour()]);
    [$tenantId, $branchId, $riceId, $eggId] = [$branch->tenant_id, $branch->id, $rice->id, $egg->id];

    // Hold the rice gate so the sweep is provably past its
    // ingredient snapshot and blocked acquiring gates. A due
    // egg batch appearing now belongs to an ingredient the
    // sweep never gated: locking/marking it anyway inverts the
    // canonical gate -> batch order (concurrent sweeps with
    // disjoint stale snapshots can deadlock on each other's
    // ungated batches). It must wait for a later pass of the
    // same sweep, which snapshots and gates it properly.
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-sweep-snapshot-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', function () use ($dir, $tenantId, $branchId, $riceId) {
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["dinevara-stock:{$tenantId}:{$branchId}:{$riceId}"]);
        file_put_contents("{$dir}/locked", '1');
        stockRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $sweep = stockRaceChild($dir, 'sweep', function () use ($branchId) {
        app(StockActions::class)->markExpiredBatches(Branch::withoutTenantScope()->findOrFail($branchId));
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/sweep.go");
    $blocked = stockRaceWaitBlocked($dir, 'sweep', 5);
    $eggBatchId = DB::table('stock_batches')->insertGetId([
        'tenant_id' => $tenantId, 'branch_id' => $branchId, 'ingredient_id' => $eggId,
        'received_at' => now()->subDays(5),
        'expiry_date' => now('Asia/Dhaka')->subDay()->toDateString(),
        'quantity_milli' => 1_000, 'remaining_milli' => 1_000,
        'unit_cost_micro' => 1, 'batch_value_paisa' => 100,
        'status' => 'active', 'source_type' => 'opening',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($sweep, $status);
    $result = (string) @file_get_contents("{$dir}/sweep.txt");
    DB::beginTransaction();

    expect($blocked)->toBeTrue()
        ->and($result)->toBe('done')
        ->and(DB::table('stock_batches')->where('id', $riceBatch->id)->value('status'))->toBe('expired')
        ->and(DB::table('stock_batches')->where('id', $eggBatchId)->value('status'))->toBe('expired');

    // Nothing remains due for a further sweep.
    expect(app(StockActions::class)->markExpiredBatches(Branch::withoutTenantScope()->findOrFail($branchId)))->toBe(0);
});

test('expiry sweep does not lock batches that are not due yet', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $riceBatch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'sweep-due-rice',
        'expires_at' => now()->addHour()->toIso8601String(),
    ]);
    DB::table('stock_batches')->where('id', $riceBatch->id)->update(['expires_at' => now()->subHour()]);
    $futureBatch = app(StockActions::class)->receiveBatch($manager, $branch, $egg, [
        'quantity_milli' => 10_000, 'batch_value_paisa' => 500,
        'source_type' => 'opening', 'idempotency_key' => 'sweep-future-egg',
        'expiry_date' => now('Asia/Dhaka')->addDay()->toDateString(),
    ]);
    $branchId = $branch->id;

    // A lock-holder holds the not-yet-due egg batch row. The
    // sweep only needs due batches, so it must finish marking
    // the rice without ever waiting on the future batch lock.
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-sweep-due-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', stockRaceLockHolder($dir, $futureBatch->id));
    $sweep = stockRaceChild($dir, 'sweep', function () use ($branchId) {
        app(StockActions::class)->markExpiredBatches(Branch::withoutTenantScope()->findOrFail($branchId));
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/sweep.go");
    $doneWhileFutureLocked = stockRaceWaitFile("{$dir}/sweep.txt", 5);
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($sweep, $status);
    $result = (string) @file_get_contents("{$dir}/sweep.txt");
    DB::beginTransaction();

    expect($doneWhileFutureLocked)->toBeTrue()
        ->and($result)->toBe('done')
        ->and(DB::table('stock_batches')->where('id', $riceBatch->id)->value('status'))->toBe('expired')
        ->and(DB::table('stock_batches')->where('id', $futureBatch->id)->value('status'))->toBe('active');
});

test('concurrent wastes crossing the reorder point open exactly one low-stock alert', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 1_000_000,
        'batch_value_paisa' => 1_000,
        'source_type' => 'opening',
        'idempotency_key' => 'low-stock-race-batch',
    ]);
    app(StockActions::class)->setReorderPoint($manager, $branch, $rice, 500_000);
    $managerId = $manager->id;
    $branchId = $branch->id;
    $riceId = $rice->id;

    // Two 300g wastes race from 1,000g: each alone stays above
    // the 500g point, together they cross to 400g. A
    // lock-holder stalls waste 0 on the batch lock; waste 1
    // must prove blocked behind it (pg_blocking_pids), and
    // exactly one alert + one outbox event may open.
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-low-stock-race-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', stockRaceLockHolder($dir, $batch->id));
    $wastes = [];
    foreach ([0, 1] as $i) {
        $wastes[$i] = stockRaceChild($dir, "waste{$i}", function () use ($managerId, $branchId, $riceId, $i) {
            app(StockActions::class)->recordMovement(
                TenantMembership::withoutTenantScope()->findOrFail($managerId),
                Branch::withoutTenantScope()->findOrFail($branchId),
                Ingredient::withoutTenantScope()->findOrFail($riceId),
                ['type' => 'waste', 'quantity_milli' => 300_000, 'reason' => 'preparation_loss',
                    'idempotency_key' => 'low-stock-race-waste-'.$i],
            );
        });
    }
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    $blocked = [];
    foreach ([0, 1] as $i) {
        touch("{$dir}/waste{$i}.go");
        $blocked[] = stockRaceWaitBlocked($dir, "waste{$i}");
    }
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    foreach ($wastes as $pid) {
        pcntl_waitpid($pid, $status);
    }
    $results = [(string) @file_get_contents("{$dir}/waste0.txt"), (string) @file_get_contents("{$dir}/waste1.txt")];
    DB::beginTransaction();

    expect($blocked)->toBe([true, true])
        ->and($results)->toBe(['done', 'done'])
        ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))->toBe(400_000)
        ->and(DB::table('stock_alerts')->where('status', 'open')->count())->toBe(1)
        ->and(DB::table('stock_alerts')->count())->toBe(1)
        ->and(DB::table('domain_event_outbox')->where('event_type', 'inventory.low_stock.opened')->count())->toBe(1);
});

test('sweep catches an expiry crossing that happens after its snapshot', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'g']);
    $riceBatch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 600,
        'source_type' => 'opening', 'idempotency_key' => 'sweep-cross-rice',
        'expires_at' => now()->addHour()->toIso8601String(),
    ]);
    DB::table('stock_batches')->where('id', $riceBatch->id)->update(['expires_at' => now()->subHour()]);
    $eggExpiry = now()->addSeconds(5);
    $eggBatch = app(StockActions::class)->receiveBatch($manager, $branch, $egg, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 600,
        'source_type' => 'opening', 'idempotency_key' => 'sweep-cross-egg',
        'expires_at' => $eggExpiry->toIso8601String(),
    ]);
    app(StockActions::class)->setReorderPoint($manager, $branch, $rice, 500_000);
    app(StockActions::class)->setReorderPoint($manager, $branch, $egg, 500_000);
    $branchId = $branch->id;

    // Snapshot sees only rice due; the sweep then blocks on the
    // held rice batch lock while egg crosses expiry. One sweep
    // call must still mark egg and open its alert, not leave
    // the crossing for the next hourly run.
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-sweep-cross-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', stockRaceLockHolder($dir, $riceBatch->id));
    $sweep = stockRaceChild($dir, 'sweep', function () use ($branchId) {
        app(StockActions::class)->markExpiredBatches(Branch::withoutTenantScope()->findOrFail($branchId));
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/sweep.go");
    $blocked = stockRaceWaitBlocked($dir, 'sweep');
    $wait = $eggExpiry->timestamp - time() + 1;
    if ($wait > 0) {
        sleep($wait);
    }
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($sweep, $status);
    $result = (string) @file_get_contents("{$dir}/sweep.txt");
    DB::beginTransaction();

    expect($blocked)->toBeTrue()
        ->and($result)->toBe('done')
        ->and(DB::table('stock_batches')->where('id', $riceBatch->id)->value('status'))->toBe('expired')
        ->and(DB::table('stock_batches')->where('id', $eggBatch->id)->value('status'))->toBe('expired')
        ->and(DB::table('stock_alerts')->where('ingredient_id', $egg->id)->where('status', 'open')->count())->toBe(1)
        ->and(DB::table('stock_alerts')->where('status', 'open')->count())->toBe(2);
});

test('alert close snapshot is the decision availability, not a later clock', function () {
    [$tenant, $branch, , $manager, $rice] = stockRaceWorld();
    $expiry = now()->addSeconds(5);
    app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 600,
        'source_type' => 'opening', 'idempotency_key' => 'close-clock-batch',
        'expires_at' => $expiry->toIso8601String(),
    ]);
    app(StockActions::class)->setReorderPoint($manager, $branch, $rice, 500_000);
    $alertId = DB::table('stock_alerts')->insertGetId([
        'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
        'status' => 'open', 'reorder_point_milli' => 500_000, 'opened_available_milli' => 400_000,
        'opened_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $managerId = $manager->id;
    $branchId = $branch->id;
    $riceId = $rice->id;

    // Available is 600k (above the point) when the receipt
    // evaluates, but closing blocks on the held alert row and
    // the batch expires during the wait. The close must record
    // the 600k decision snapshot — never a recomputed 1k that
    // contradicts closing for being above the point — and the
    // post-receipt excluding evaluation then opens a fresh
    // alert at 0 (the expiry crossing), which the including
    // evaluation at 1k leaves open.
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-close-clock-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', function () use ($dir, $alertId) {
        DB::beginTransaction();
        DB::table('stock_alerts')->where('id', $alertId)->lockForUpdate()->first();
        file_put_contents("{$dir}/locked", '1');
        stockRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $receipt = stockRaceChild($dir, 'receipt', function () use ($managerId, $branchId, $riceId) {
        app(StockActions::class)->receiveBatch(
            TenantMembership::withoutTenantScope()->findOrFail($managerId),
            Branch::withoutTenantScope()->findOrFail($branchId),
            Ingredient::withoutTenantScope()->findOrFail($riceId),
            ['quantity_milli' => 1_000, 'batch_value_paisa' => 1,
                'source_type' => 'opening', 'idempotency_key' => 'close-clock-receipt'],
        );
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/receipt.go");
    $blocked = stockRaceWaitBlocked($dir, 'receipt');
    $wait = $expiry->timestamp - time() + 1;
    if ($wait > 0) {
        sleep($wait);
    }
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($receipt, $status);
    $result = (string) @file_get_contents("{$dir}/receipt.txt");
    DB::beginTransaction();

    $first = DB::table('stock_alerts')->where('id', $alertId)->first();
    expect($blocked)->toBeTrue()
        ->and($result)->toBe('done')
        ->and($first->status)->toBe('closed')
        ->and((int) $first->closed_available_milli)->toBe(600_000)
        ->and(DB::table('stock_alerts')->where('status', 'open')->count())->toBe(1)
        ->and((int) DB::table('stock_alerts')->where('status', 'open')->value('opened_available_milli'))->toBe(0);
});

test('expiry during a receipt after its pre-check still opens then closes or holds the alert', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $managerId = $manager->id;
    $branchId = $branch->id;

    // Rice restores above the point (open then close); egg lands
    // exactly on it (open, stays open). In both rounds the old
    // batch is still available at the receipt's pre-receipt
    // evaluation and expires only while the receipt is blocked
    // after that check: a holder's FOR UPDATE on the ingredient
    // row stalls the new batch's FK key-share, proven with
    // pg_blocking_pids. The crossing must not be masked by the
    // restoring quantity.
    foreach ([[$rice, 600_000, 'closed'], [$egg, 500_000, 'open']] as [$ingredient, $restoreQty, $expectedStatus]) {
        $expiry = now()->addSeconds(6);
        app(StockActions::class)->receiveBatch($manager, $branch, $ingredient, [
            'quantity_milli' => 600_000, 'batch_value_paisa' => 600,
            'source_type' => 'opening', 'idempotency_key' => 'mid-receipt-old-'.$ingredient->id,
            'expires_at' => $expiry->toIso8601String(),
        ]);
        app(StockActions::class)->setReorderPoint($manager, $branch, $ingredient, 500_000);
        $ingredientId = $ingredient->id;

        DB::commit();
        DB::disconnect();
        $dir = sys_get_temp_dir().'/dinevara-mid-receipt-'.getmypid().'-'.uniqid();
        mkdir($dir, 0777, true);
        $holder = stockRaceChild($dir, 'holder', function () use ($dir, $ingredientId) {
            DB::beginTransaction();
            DB::table('ingredients')->where('id', $ingredientId)->lockForUpdate()->first();
            file_put_contents("{$dir}/locked", '1');
            stockRaceWaitFile("{$dir}/release");
            DB::commit();
        });
        $receipt = stockRaceChild($dir, 'receipt', function () use ($managerId, $branchId, $ingredientId, $restoreQty) {
            app(StockActions::class)->receiveBatch(
                TenantMembership::withoutTenantScope()->findOrFail($managerId),
                Branch::withoutTenantScope()->findOrFail($branchId),
                Ingredient::withoutTenantScope()->findOrFail($ingredientId),
                ['quantity_milli' => $restoreQty, 'batch_value_paisa' => 600,
                    'source_type' => 'opening', 'idempotency_key' => 'mid-receipt-new-'.$ingredientId],
            );
        });
        DB::reconnect();
        touch("{$dir}/holder.go");
        stockRaceWaitFile("{$dir}/locked");
        touch("{$dir}/receipt.go");
        $blocked = stockRaceWaitBlocked($dir, 'receipt');
        $wait = $expiry->timestamp - time() + 1;
        if ($wait > 0) {
            sleep($wait);
        }
        touch("{$dir}/release");
        pcntl_waitpid($holder, $status);
        pcntl_waitpid($receipt, $status);
        $result = (string) @file_get_contents("{$dir}/receipt.txt");
        DB::beginTransaction();

        $alert = DB::table('stock_alerts')->where('ingredient_id', $ingredientId)->sole();
        expect($blocked)->toBeTrue()
            ->and($result)->toBe('done')
            ->and($alert->status)->toBe($expectedStatus)
            ->and((int) $alert->opened_available_milli)->toBe(0);
        if ($expectedStatus === 'closed') {
            expect((int) $alert->closed_available_milli)->toBe(600_000);
        }
        // Refresh models for the next round's setup.
        $manager = TenantMembership::withoutTenantScope()->findOrFail($managerId);
        $branch = Branch::withoutTenantScope()->findOrFail($branchId);
    }
    expect(DB::table('domain_event_outbox')->where('event_type', 'inventory.low_stock.opened')->count())->toBe(2)
        ->and(DB::table('domain_event_outbox')->where('event_type', 'inventory.low_stock.closed')->count())->toBe(1);
});

test('expiry sweep passes are bounded per branch and the remainder waits for the next sweep', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    DB::table('stock_batches')->insert([
        'tenant_id' => $manager->tenant_id, 'branch_id' => $branch->id, 'ingredient_id' => $rice->id,
        'received_at' => now()->subDays(5), 'expires_at' => now()->subHour(),
        'quantity_milli' => 1_000, 'remaining_milli' => 1_000, 'allocated_milli' => 0,
        'unit_cost_micro' => 1, 'batch_value_paisa' => 10, 'allocated_value_paisa' => 0,
        'status' => 'active', 'source_type' => 'opening', 'idempotency_key' => 'sweep-bound-0',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    // Each marked batch spawns one more already-due batch (up to
    // 12), simulating expiries that keep appearing after every
    // snapshot. Without a bound one sweep call would chase them
    // all — and with a continuous stream, never finish, starving
    // later branches in the hourly run.
    DB::statement(<<<'SQL'
        CREATE OR REPLACE FUNCTION sweep_bound_spawn() RETURNS trigger AS $$
        DECLARE spawned int;
        BEGIN
            SELECT count(*) INTO spawned FROM stock_batches WHERE idempotency_key LIKE 'sweep-bound-gen-%';
            IF spawned < 12 THEN
                INSERT INTO stock_batches (tenant_id, branch_id, ingredient_id, received_at, expires_at,
                    quantity_milli, remaining_milli, allocated_milli, unit_cost_micro, batch_value_paisa,
                    allocated_value_paisa, status, source_type, idempotency_key, created_at, updated_at)
                VALUES (NEW.tenant_id, NEW.branch_id, NEW.ingredient_id, now() - interval '5 days',
                    now() - interval '1 hour', 1000, 1000, 0, 1, 10, 0, 'active', 'opening',
                    'sweep-bound-gen-' || (spawned + 1), now(), now());
            END IF;
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql
        SQL);
    DB::statement('DROP TRIGGER IF EXISTS sweep_bound_spawn ON stock_batches');
    DB::statement("CREATE TRIGGER sweep_bound_spawn AFTER UPDATE OF status ON stock_batches FOR EACH ROW WHEN (NEW.status = 'expired') EXECUTE FUNCTION sweep_bound_spawn()");
    try {
        $marked = app(StockActions::class)->markExpiredBatches($branch);
        // 10 passes mark the initial batch + 9 spawned ones;
        // the 10th spawned batch is still due and active.
        expect($marked)->toBe(StockActions::MAX_EXPIRY_SWEEP_PASSES_PER_BRANCH)
            ->and(DB::table('stock_batches')->where('status', 'active')->count())->toBe(1);
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS sweep_bound_spawn ON stock_batches');
        DB::statement('DROP FUNCTION IF EXISTS sweep_bound_spawn()');
    }
    // The bounded remainder is picked up by the next sweep.
    expect(app(StockActions::class)->markExpiredBatches($branch))->toBe(1)
        ->and(DB::table('stock_batches')->where('status', 'active')->count())->toBe(0);
});

test('concurrent count opens for one ingredient: exactly one in-flight count', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 1_000_000, 'batch_value_paisa' => 10_000,
        'source_type' => 'opening', 'idempotency_key' => 'count-race-batch',
    ]);
    [$managerId, $branchId, $riceId, $tenantId] = [$manager->id, $branch->id, $rice->id, $branch->tenant_id];

    // The batch lock-holder stalls writer A only if A locks
    // batches; count open serialises on the ingredient gate
    // instead, so hold the gate directly: both opens must
    // prove pg_blocking_pids contention behind it.
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-count-race-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', function () use ($dir, $tenantId, $branchId, $riceId) {
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["dinevara-stock:{$tenantId}:{$branchId}:{$riceId}"]);
        file_put_contents("{$dir}/locked", '1');
        stockRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $open = fn (string $key) => function () use ($managerId, $branchId, $riceId, $key) {
        app(StockActions::class)->openStockCount(
            TenantMembership::withoutTenantScope()->findOrFail($managerId),
            Branch::withoutTenantScope()->findOrFail($branchId),
            [$riceId],
            ['idempotency_key' => $key],
        );
    };
    $a = stockRaceChild($dir, 'a', $open('count-race-open-a'));
    $b = stockRaceChild($dir, 'b', $open('count-race-open-b'));
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/a.go");
    $blockedA = stockRaceWaitBlocked($dir, 'a');
    touch("{$dir}/b.go");
    $blockedB = stockRaceWaitBlocked($dir, 'b');
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($a, $status);
    pcntl_waitpid($b, $status);
    $results = [
        (string) @file_get_contents("{$dir}/a.txt"),
        (string) @file_get_contents("{$dir}/b.txt"),
    ];
    DB::beginTransaction();

    sort($results);
    expect([$blockedA, $blockedB])->toBe([true, true])
        ->and($results[0])->toBe('done')
        ->and($results[1])->toStartWith('error:')
        ->and(DB::table('stock_counts')->count())->toBe(1)
        ->and(DB::table('stock_count_lines')->whereNotNull('active_key')->count())->toBe(1)
        ->and((int) DB::table('stock_count_lines')->value('expected_milli'))->toBe(1_000_000);
});

test('concurrent count approvals post the variance exactly once', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 1_000_000, 'batch_value_paisa' => 10_000,
        'source_type' => 'opening', 'idempotency_key' => 'count-approve-race-batch',
    ]);
    $actions = app(StockActions::class);
    $count = $actions->openStockCount($manager, $branch, [$rice->id], ['idempotency_key' => 'count-approve-race-open']);
    $actions->submitStockCount($manager, $count, [$rice->id => 990_000], ['idempotency_key' => 'count-approve-race-submit']);
    [$managerId, $countId] = [$manager->id, $count->id];

    $approve = fn (string $key) => function () use ($managerId, $countId, $key) {
        app(StockActions::class)->approveStockCount(
            TenantMembership::withoutTenantScope()->findOrFail($managerId),
            StockCount::withoutTenantScope()->findOrFail($countId),
            ['idempotency_key' => $key],
        );
    };
    [$results, $blocked] = stockRaceTwoWriters($batch->id, $approve('count-approve-race-a'), $approve('count-approve-race-b'));

    sort($results);
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toBe('done')
        ->and($results[1])->toStartWith('error:')
        ->and(DB::table('stock_counts')->where('status', 'approved')->count())->toBe(1)
        ->and(DB::table('stock_movements')->where('type', 'count_variance')->count())->toBe(1)
        ->and((int) DB::table('stock_movements')->where('type', 'count_variance')->sum('quantity_milli'))->toBe(-10_000)
        ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))->toBe(990_000);
});

test('concurrent approvals cannot bypass re-review; acknowledged approval posts once', function () {
    [$tenant, $branch, , $manager, $rice] = stockRaceWorld();
    $cashier = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'cashier']);
    $actions = app(StockActions::class);
    $actions->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 10_000_000, 'batch_value_paisa' => 6_000_000,
        'source_type' => 'opening', 'idempotency_key' => 'rereview-race-cheap',
        'expiry_date' => now('Asia/Dhaka')->addMonth()->toDateString(),
    ]);
    $expensive = $actions->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 100_000, 'batch_value_paisa' => 200_000,
        'source_type' => 'opening', 'idempotency_key' => 'rereview-race-expensive',
        'expiry_date' => now('Asia/Dhaka')->addDay()->toDateString(),
    ]);
    $count = $actions->openStockCount($cashier, $branch, [$rice->id], ['idempotency_key' => 'rereview-race-open']);
    $actions->submitStockCount($cashier, $count, [$rice->id => 10_000_000], ['idempotency_key' => 'rereview-race-submit']);
    [$managerId, $countId] = [$manager->id, $count->id];

    // Two approvers race with different keys, neither having
    // seen the recomputed figures. The first is returned for
    // re-review; the second, already in flight behind the
    // lock-holder/gates, must not approve on the pinned hash
    // it never acknowledged.
    [$results, $blocked] = stockRaceTwoWriters($expensive->id,
        function () use ($managerId, $countId) {
            app(StockActions::class)->approveStockCount(
                TenantMembership::query()->findOrFail($managerId),
                StockCount::withoutTenantScope()->findOrFail($countId),
                ['idempotency_key' => 'rereview-race-approve-a'],
            );
        },
        function () use ($managerId, $countId) {
            app(StockActions::class)->approveStockCount(
                TenantMembership::query()->findOrFail($managerId),
                StockCount::withoutTenantScope()->findOrFail($countId),
                ['idempotency_key' => 'rereview-race-approve-b'],
            );
        },
    );

    expect($blocked)->toBe([true, true])
        ->and($results[0])->toContain('re-review')
        ->and($results[1])->toContain('re-review')
        ->and(DB::table('stock_counts')->where('id', $countId)->value('status'))->toBe('submitted')
        ->and(DB::table('stock_movements')->where('type', 'count_variance')->count())->toBe(0);

    // Deliberate acknowledged re-approval posts exactly once.
    $pinned = DB::table('stock_counts')->where('id', $countId)->value('rereview_snapshot_hash');
    app(StockActions::class)->approveStockCount(
        TenantMembership::query()->findOrFail($managerId),
        StockCount::withoutTenantScope()->findOrFail($countId),
        ['idempotency_key' => 'rereview-race-approve-c', 'rereview_snapshot_hash' => $pinned],
    );
    expect(DB::table('stock_counts')->where('id', $countId)->value('status'))->toBe('approved')
        ->and((int) DB::table('stock_movements')->where('type', 'count_variance')->sum('cost_paisa'))->toBe(-200_000);
});

test('concurrent same-key re-review retries replay the outcome after the trigger drops', function () {
    [$tenant, $branch, , $manager, $rice] = stockRaceWorld();
    $cashier = TenantMembership::factory()->create(['tenant_id' => $tenant->id, 'role' => 'cashier']);
    $actions = app(StockActions::class);
    $actions->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 10_000_000, 'batch_value_paisa' => 6_000_000,
        'source_type' => 'opening', 'idempotency_key' => 'rereview-drop-race-cheap',
        'expiry_date' => now('Asia/Dhaka')->addMonth()->toDateString(),
    ]);
    $expensive = $actions->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 100_000, 'batch_value_paisa' => 200_000,
        'source_type' => 'opening', 'idempotency_key' => 'rereview-drop-race-expensive',
        'expiry_date' => now('Asia/Dhaka')->addDay()->toDateString(),
    ]);
    $count = $actions->openStockCount($cashier, $branch, [$rice->id], ['idempotency_key' => 'rereview-drop-race-open']);
    $actions->submitStockCount($cashier, $count, [$rice->id => 10_000_000], ['idempotency_key' => 'rereview-drop-race-submit']);
    try {
        $actions->approveStockCount($manager, $count, ['idempotency_key' => 'rereview-drop-race-approve']);
        $this->fail('first approval should return for re-review');
    } catch (ValidationException) {
    }
    // Trigger drops: waste most of the expensive batch.
    $actions->recordMovement($manager, $branch, $rice, [
        'type' => 'waste', 'quantity_milli' => 90_000, 'reason' => 'dropped',
        'idempotency_key' => 'rereview-drop-race-waste',
    ]);
    [$managerId, $countId] = [$manager->id, $count->id];
    $retry = fn () => function () use ($managerId, $countId) {
        app(StockActions::class)->approveStockCount(
            TenantMembership::query()->findOrFail($managerId),
            StockCount::withoutTenantScope()->findOrFail($countId),
            ['idempotency_key' => 'rereview-drop-race-approve'],
        );
    };
    [$results, $blocked] = stockRaceTwoWriters($countId, $retry(), $retry(), 'stock_counts');

    expect($blocked)->toBe([true, true])
        ->and($results[0])->toContain('re-review')
        ->and($results[1])->toContain('re-review')
        ->and(DB::table('stock_counts')->where('id', $countId)->value('status'))->toBe('submitted')
        ->and(DB::table('stock_movements')->where('type', 'count_variance')->count())->toBe(0)
        ->and(DB::table('stock_idempotency_keys')->where('idempotency_key', 'rereview-drop-race-approve')->value('outcome'))->toBe('rereview');

    // A fresh attempt approves on the now-small figures.
    app(StockActions::class)->approveStockCount(
        TenantMembership::query()->findOrFail($managerId),
        StockCount::withoutTenantScope()->findOrFail($countId),
        ['idempotency_key' => 'rereview-drop-race-fresh'],
    );
    expect(DB::table('stock_counts')->where('id', $countId)->value('status'))->toBe('approved');
});

test('concurrent same-key separation-denied retries replay the outcome after the trigger drops', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    $actions = app(StockActions::class);
    $actions->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 10_000_000, 'batch_value_paisa' => 6_000_000,
        'source_type' => 'opening', 'idempotency_key' => 'denied-drop-race-cheap',
        'expiry_date' => now('Asia/Dhaka')->addMonth()->toDateString(),
    ]);
    $actions->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 100_000, 'batch_value_paisa' => 200_000,
        'source_type' => 'opening', 'idempotency_key' => 'denied-drop-race-expensive',
        'expiry_date' => now('Asia/Dhaka')->addDay()->toDateString(),
    ]);
    // Manager counts and submits: separation denies approval.
    $count = $actions->openStockCount($manager, $branch, [$rice->id], ['idempotency_key' => 'denied-drop-race-open']);
    $actions->submitStockCount($manager, $count, [$rice->id => 10_000_000], ['idempotency_key' => 'denied-drop-race-submit']);
    try {
        $actions->approveStockCount($manager, $count, ['idempotency_key' => 'denied-drop-race-approve']);
        $this->fail('first approval should be separation-denied');
    } catch (AuthorizationException) {
    }
    // Trigger drops: waste most of the expensive batch.
    $actions->recordMovement($manager, $branch, $rice, [
        'type' => 'waste', 'quantity_milli' => 90_000, 'reason' => 'dropped',
        'idempotency_key' => 'denied-drop-race-waste',
    ]);
    [$managerId, $countId] = [$manager->id, $count->id];
    $retry = fn () => function () use ($managerId, $countId) {
        app(StockActions::class)->approveStockCount(
            TenantMembership::query()->findOrFail($managerId),
            StockCount::withoutTenantScope()->findOrFail($countId),
            ['idempotency_key' => 'denied-drop-race-approve'],
        );
    };
    [$results, $blocked] = stockRaceTwoWriters($countId, $retry(), $retry(), 'stock_counts');

    expect($blocked)->toBe([true, true])
        ->and($results[0])->toContain('counter cannot approve')
        ->and($results[1])->toContain('counter cannot approve')
        ->and(DB::table('stock_counts')->where('id', $countId)->value('status'))->toBe('submitted')
        ->and(DB::table('stock_movements')->where('type', 'count_variance')->count())->toBe(0)
        ->and(DB::table('stock_idempotency_keys')->where('idempotency_key', 'denied-drop-race-approve')->value('outcome'))->toBe('denied');

    // A fresh attempt approves on the now-small figures.
    app(StockActions::class)->approveStockCount(
        TenantMembership::query()->findOrFail($managerId),
        StockCount::withoutTenantScope()->findOrFail($countId),
        ['idempotency_key' => 'denied-drop-race-fresh'],
    );
    expect(DB::table('stock_counts')->where('id', $countId)->value('status'))->toBe('approved');
});

test('transfer approval and waste competing for the last batch: exactly one wins', function () {
    [$tenant, $branch, , $manager, $rice] = stockRaceWorld();
    $banani = $tenant->branches()->create(['name' => 'Banani', 'slug' => 'banani', 'is_active' => true]);
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'transfer-race-batch',
    ]);
    $transfer = app(StockActions::class)->requestStockTransfer($manager, $branch, $banani, [$rice->id => 600_000], [
        'idempotency_key' => 'transfer-race-request',
    ]);
    [$managerId, $branchId, $riceId, $transferId] = [$manager->id, $branch->id, $rice->id, $transfer->id];

    [$results, $blocked] = stockRaceTwoWriters($batch->id,
        function () use ($managerId, $transferId) {
            app(StockActions::class)->approveStockTransfer(
                TenantMembership::query()->findOrFail($managerId),
                StockTransfer::withoutTenantScope()->findOrFail($transferId),
                ['idempotency_key' => 'transfer-race-approve'],
            );
        },
        function () use ($managerId, $branchId, $riceId) {
            app(StockActions::class)->recordMovement(
                TenantMembership::query()->findOrFail($managerId),
                Branch::withoutTenantScope()->findOrFail($branchId),
                Ingredient::withoutTenantScope()->findOrFail($riceId),
                ['type' => 'waste', 'quantity_milli' => 600_000, 'reason' => 'dropped', 'idempotency_key' => 'transfer-race-waste'],
            );
        },
    );

    // Exactly one consumer takes the 600g; never both, never
    // negative, allocation value preserved if transfer won.
    $outQty = -(int) DB::table('stock_movements')->where('type', 'transfer_out')->sum('quantity_milli');
    $wasteQty = -(int) DB::table('stock_movements')->where('type', 'waste')->sum('quantity_milli');
    expect($blocked)->toBe([true, true])
        ->and($outQty + $wasteQty)->toBe(600_000)
        ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))->toBe(0)
        ->and(DB::table('stock_transfer_allocations')->count())->toBe($outQty > 0 ? 1 : 0);
    if ($outQty > 0) {
        expect((int) DB::table('stock_transfer_allocations')->value('allocated_value_paisa'))->toBe(6_000)
            ->and($results[0])->toBe('done');
    } else {
        expect($results[1])->toBe('done');
    }
});

test('concurrent receives of one transfer create destination batches exactly once', function () {
    [$tenant, $branch, , $manager, $rice] = stockRaceWorld();
    $banani = $tenant->branches()->create(['name' => 'Banani', 'slug' => 'banani', 'is_active' => true]);
    app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'transfer-receive-race-batch',
    ]);
    $actions = app(StockActions::class);
    $transfer = $actions->requestStockTransfer($manager, $branch, $banani, [$rice->id => 600_000], [
        'idempotency_key' => 'transfer-receive-race-request',
    ]);
    $actions->approveStockTransfer($manager, $transfer, ['idempotency_key' => 'transfer-receive-race-approve']);
    $actions->dispatchStockTransfer($manager, $transfer, ['idempotency_key' => 'transfer-receive-race-dispatch']);
    [$managerId, $transferId, $bananiId] = [$manager->id, $transfer->id, $banani->id];

    $receive = fn (string $key) => function () use ($managerId, $transferId, $key) {
        app(StockActions::class)->receiveStockTransfer(
            TenantMembership::query()->findOrFail($managerId),
            StockTransfer::withoutTenantScope()->findOrFail($transferId),
            ['idempotency_key' => $key],
        );
    };
    [$results, $blocked] = stockRaceTwoWriters(
        $transferId,
        $receive('transfer-receive-race-1'),
        $receive('transfer-receive-race-2'),
        'stock_transfers',
    );

    expect($blocked)->toBe([true, true])
        ->and(collect($results)->filter(fn ($r) => $r === 'done')->count())->toBe(1)
        ->and(DB::table('stock_batches')->where('branch_id', $bananiId)->count())->toBe(1)
        ->and(DB::table('stock_movements')->where('type', 'transfer_in')->count())->toBe(1)
        ->and(DB::table('stock_transfers')->where('id', $transferId)->value('status'))->toBe('received');
});

test('concurrent receive and cancel of one transfer: exactly one wins', function () {
    [$tenant, $branch, , $manager, $rice] = stockRaceWorld();
    $banani = $tenant->branches()->create(['name' => 'Banani', 'slug' => 'banani', 'is_active' => true]);
    $batch = app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'transfer-rc-race-batch',
    ]);
    $actions = app(StockActions::class);
    $transfer = $actions->requestStockTransfer($manager, $branch, $banani, [$rice->id => 600_000], [
        'idempotency_key' => 'transfer-rc-race-request',
    ]);
    $actions->approveStockTransfer($manager, $transfer, ['idempotency_key' => 'transfer-rc-race-approve']);
    $actions->dispatchStockTransfer($manager, $transfer, ['idempotency_key' => 'transfer-rc-race-dispatch']);
    [$managerId, $transferId, $branchId, $bananiId] = [$manager->id, $transfer->id, $branch->id, $banani->id];

    [$results, $blocked] = stockRaceTwoWriters($transferId,
        function () use ($managerId, $transferId) {
            app(StockActions::class)->receiveStockTransfer(
                TenantMembership::query()->findOrFail($managerId),
                StockTransfer::withoutTenantScope()->findOrFail($transferId),
                ['idempotency_key' => 'transfer-rc-race-receive'],
            );
        },
        function () use ($managerId, $transferId) {
            app(StockActions::class)->cancelStockTransfer(
                TenantMembership::query()->findOrFail($managerId),
                StockTransfer::withoutTenantScope()->findOrFail($transferId),
                ['idempotency_key' => 'transfer-rc-race-cancel', 'reason' => 'truck broke down'],
            );
        },
        'stock_transfers',
    );

    // Exactly one terminal outcome, and the stock sits at
    // exactly one branch: received at Banani xor restored at
    // Main — never both, never neither, one transfer_in total.
    $status = DB::table('stock_transfers')->where('id', $transferId)->value('status');
    expect($blocked)->toBe([true, true])
        ->and(collect($results)->filter(fn ($r) => $r === 'done')->count())->toBe(1)
        ->and(DB::table('stock_movements')->where('type', 'transfer_in')->count())->toBe(1);
    if ($status === 'received') {
        expect($results[0])->toBe('done')
            ->and(DB::table('stock_batches')->where('branch_id', $bananiId)->count())->toBe(1)
            ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))->toBe(0)
            ->and((int) DB::table('stock_movements')->where('type', 'transfer_in')->value('branch_id'))->toBe($bananiId);
    } else {
        expect($status)->toBe('cancelled')
            ->and($results[1])->toBe('done')
            ->and(DB::table('stock_batches')->where('branch_id', $bananiId)->count())->toBe(0)
            ->and((int) DB::table('stock_batches')->where('id', $batch->id)->value('remaining_milli'))->toBe(600_000)
            ->and((int) DB::table('stock_movements')->where('type', 'transfer_in')->value('branch_id'))->toBe($branchId);
    }
});

test('expiry at the destination during a transfer receipt is not masked by the arriving stock', function () {
    [$tenant, $branch, , $manager, $rice] = stockRaceWorld();
    $banani = $tenant->branches()->create(['name' => 'Banani', 'slug' => 'banani', 'is_active' => true]);
    $actions = app(StockActions::class);
    // Two source batches: receipt creates two destination
    // batches, so the paired excluding evaluation must exclude
    // both — excluding one would leave 300k above the 200k
    // point and mask the crossing.
    foreach (['a', 'b'] as $suffix) {
        $actions->receiveBatch($manager, $branch, $rice, [
            'quantity_milli' => 300_000, 'batch_value_paisa' => 3_000,
            'source_type' => 'opening', 'idempotency_key' => 'transfer-expiry-receive-source-'.$suffix,
        ]);
    }
    $expiry = now()->addSeconds(6);
    $actions->receiveBatch($manager, $banani, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'transfer-expiry-receive-old',
        'expires_at' => $expiry->toIso8601String(),
    ]);
    $actions->setReorderPoint($manager, $banani, $rice, 200_000);
    $transfer = $actions->requestStockTransfer($manager, $branch, $banani, [$rice->id => 600_000], [
        'idempotency_key' => 'transfer-expiry-receive-request',
    ]);
    $actions->approveStockTransfer($manager, $transfer, ['idempotency_key' => 'transfer-expiry-receive-approve']);
    $actions->dispatchStockTransfer($manager, $transfer, ['idempotency_key' => 'transfer-expiry-receive-dispatch']);
    [$managerId, $transferId, $riceId, $bananiId] = [$manager->id, $transfer->id, $rice->id, $banani->id];

    // The destination batch is still available at the receipt's
    // pre-evaluation and expires only while the receipt stalls
    // after it: a holder's FOR UPDATE on the ingredient row
    // blocks the destination batch insert's FK key-share,
    // proven with pg_blocking_pids. The crossing (600k -> 0,
    // below the 200k point) must open its alert on the paired
    // excluding evaluation before the including evaluation
    // (600k arrived) closes it — never masked.
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-transfer-expiry-receive-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', function () use ($dir, $riceId) {
        DB::beginTransaction();
        DB::table('ingredients')->where('id', $riceId)->lockForUpdate()->first();
        file_put_contents("{$dir}/locked", '1');
        stockRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $receive = stockRaceChild($dir, 'receive', function () use ($managerId, $transferId) {
        app(StockActions::class)->receiveStockTransfer(
            TenantMembership::withoutTenantScope()->findOrFail($managerId),
            StockTransfer::withoutTenantScope()->findOrFail($transferId),
            ['idempotency_key' => 'transfer-expiry-receive-receive'],
        );
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/receive.go");
    $blocked = stockRaceWaitBlocked($dir, 'receive');
    $wait = $expiry->timestamp - time() + 1;
    if ($wait > 0) {
        sleep($wait);
    }
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($receive, $status);
    $result = (string) @file_get_contents("{$dir}/receive.txt");
    DB::beginTransaction();

    $alert = DB::table('stock_alerts')->where('branch_id', $bananiId)->sole();
    expect($blocked)->toBeTrue()
        ->and($result)->toBe('done')
        ->and(DB::table('stock_transfers')->where('id', $transferId)->value('status'))->toBe('received')
        ->and($alert->status)->toBe('closed')
        ->and((int) $alert->opened_available_milli)->toBe(0)
        ->and((int) $alert->closed_available_milli)->toBe(600_000);

    // Exactly on the point: arriving stock restores
    // availability to the point itself, so the alert the
    // excluding evaluation opens stays open.
    $manager = TenantMembership::withoutTenantScope()->findOrFail($managerId);
    $branch = Branch::withoutTenantScope()->findOrFail($branch->id);
    $banani = Branch::withoutTenantScope()->findOrFail($bananiId);
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $actions->receiveBatch($manager, $branch, $egg, [
        'quantity_milli' => 500_000, 'batch_value_paisa' => 5_000,
        'source_type' => 'opening', 'idempotency_key' => 'transfer-expiry-receive-egg-source',
    ]);
    $eggExpiry = now()->addSeconds(6);
    $actions->receiveBatch($manager, $banani, $egg, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'transfer-expiry-receive-egg-old',
        'expires_at' => $eggExpiry->toIso8601String(),
    ]);
    $actions->setReorderPoint($manager, $banani, $egg, 500_000);
    $eggTransfer = $actions->requestStockTransfer($manager, $branch, $banani, [$egg->id => 500_000], [
        'idempotency_key' => 'transfer-expiry-receive-egg-request',
    ]);
    $actions->approveStockTransfer($manager, $eggTransfer, ['idempotency_key' => 'transfer-expiry-receive-egg-approve']);
    $actions->dispatchStockTransfer($manager, $eggTransfer, ['idempotency_key' => 'transfer-expiry-receive-egg-dispatch']);
    [$eggId, $eggTransferId] = [$egg->id, $eggTransfer->id];

    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-transfer-expiry-receive-egg-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', function () use ($dir, $eggId) {
        DB::beginTransaction();
        DB::table('ingredients')->where('id', $eggId)->lockForUpdate()->first();
        file_put_contents("{$dir}/locked", '1');
        stockRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $receive = stockRaceChild($dir, 'receive', function () use ($managerId, $eggTransferId) {
        app(StockActions::class)->receiveStockTransfer(
            TenantMembership::withoutTenantScope()->findOrFail($managerId),
            StockTransfer::withoutTenantScope()->findOrFail($eggTransferId),
            ['idempotency_key' => 'transfer-expiry-receive-egg-receive'],
        );
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/receive.go");
    $blocked = stockRaceWaitBlocked($dir, 'receive');
    $wait = $eggExpiry->timestamp - time() + 1;
    if ($wait > 0) {
        sleep($wait);
    }
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($receive, $status);
    $result = (string) @file_get_contents("{$dir}/receive.txt");
    DB::beginTransaction();

    $eggAlert = DB::table('stock_alerts')->where('branch_id', $bananiId)->where('ingredient_id', $eggId)->sole();
    expect($blocked)->toBeTrue()
        ->and($result)->toBe('done')
        ->and($eggAlert->status)->toBe('open')
        ->and((int) $eggAlert->opened_available_milli)->toBe(0);
});

test('expiry at the source during a transfer cancel is not masked by the restored stock', function () {
    [$tenant, $branch, , $manager, $rice] = stockRaceWorld();
    $banani = $tenant->branches()->create(['name' => 'Banani', 'slug' => 'banani', 'is_active' => true]);
    $actions = app(StockActions::class);
    $actions->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'transfer-expiry-cancel-source',
    ]);
    $transfer = $actions->requestStockTransfer($manager, $branch, $banani, [$rice->id => 600_000], [
        'idempotency_key' => 'transfer-expiry-cancel-request',
    ]);
    $actions->approveStockTransfer($manager, $transfer, ['idempotency_key' => 'transfer-expiry-cancel-approve']);
    $actions->dispatchStockTransfer($manager, $transfer, ['idempotency_key' => 'transfer-expiry-cancel-dispatch']);
    // A later batch keeps the source above its point until it
    // expires during the cancel.
    $expiry = now()->addSeconds(6);
    $actions->receiveBatch($manager, $branch, $rice, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'transfer-expiry-cancel-later',
        'expires_at' => $expiry->toIso8601String(),
    ]);
    $actions->setReorderPoint($manager, $branch, $rice, 500_000);
    [$managerId, $transferId, $riceId, $branchId] = [$manager->id, $transfer->id, $rice->id, $branch->id];

    // Still available at the cancel's pre-evaluation; expires
    // while the cancel stalls after it on the ingredient row
    // lock (movement insert FK key-share), proven with
    // pg_blocking_pids. The crossing (600k -> 0 below the 500k
    // point) must open on the paired excluding-restored
    // evaluation before the including evaluation (600k
    // restored) closes it.
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-transfer-expiry-cancel-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', function () use ($dir, $riceId) {
        DB::beginTransaction();
        DB::table('ingredients')->where('id', $riceId)->lockForUpdate()->first();
        file_put_contents("{$dir}/locked", '1');
        stockRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $cancel = stockRaceChild($dir, 'cancel', function () use ($managerId, $transferId) {
        app(StockActions::class)->cancelStockTransfer(
            TenantMembership::withoutTenantScope()->findOrFail($managerId),
            StockTransfer::withoutTenantScope()->findOrFail($transferId),
            ['idempotency_key' => 'transfer-expiry-cancel-cancel', 'reason' => 'truck broke down'],
        );
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/cancel.go");
    $blocked = stockRaceWaitBlocked($dir, 'cancel');
    $wait = $expiry->timestamp - time() + 1;
    if ($wait > 0) {
        sleep($wait);
    }
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($cancel, $status);
    $result = (string) @file_get_contents("{$dir}/cancel.txt");
    DB::beginTransaction();

    $alert = DB::table('stock_alerts')->where('branch_id', $branchId)->sole();
    expect($blocked)->toBeTrue()
        ->and($result)->toBe('done')
        ->and(DB::table('stock_transfers')->where('id', $transferId)->value('status'))->toBe('cancelled')
        ->and($alert->status)->toBe('closed')
        ->and((int) $alert->opened_available_milli)->toBe(0)
        ->and((int) $alert->closed_available_milli)->toBe(600_000);

    // Exactly on the point: restored stock lands availability
    // on the point itself, so the opened alert stays open.
    $manager = TenantMembership::withoutTenantScope()->findOrFail($managerId);
    $branch = Branch::withoutTenantScope()->findOrFail($branchId);
    $banani = Branch::withoutTenantScope()->findOrFail($banani->id);
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    $actions->receiveBatch($manager, $branch, $egg, [
        'quantity_milli' => 500_000, 'batch_value_paisa' => 5_000,
        'source_type' => 'opening', 'idempotency_key' => 'transfer-expiry-cancel-egg-source',
    ]);
    $eggTransfer = $actions->requestStockTransfer($manager, $branch, $banani, [$egg->id => 500_000], [
        'idempotency_key' => 'transfer-expiry-cancel-egg-request',
    ]);
    $actions->approveStockTransfer($manager, $eggTransfer, ['idempotency_key' => 'transfer-expiry-cancel-egg-approve']);
    $actions->dispatchStockTransfer($manager, $eggTransfer, ['idempotency_key' => 'transfer-expiry-cancel-egg-dispatch']);
    $eggExpiry = now()->addSeconds(6);
    $actions->receiveBatch($manager, $branch, $egg, [
        'quantity_milli' => 600_000, 'batch_value_paisa' => 6_000,
        'source_type' => 'opening', 'idempotency_key' => 'transfer-expiry-cancel-egg-later',
        'expires_at' => $eggExpiry->toIso8601String(),
    ]);
    $actions->setReorderPoint($manager, $branch, $egg, 500_000);
    [$eggId, $eggTransferId] = [$egg->id, $eggTransfer->id];

    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-transfer-expiry-cancel-egg-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', function () use ($dir, $eggId) {
        DB::beginTransaction();
        DB::table('ingredients')->where('id', $eggId)->lockForUpdate()->first();
        file_put_contents("{$dir}/locked", '1');
        stockRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $cancel = stockRaceChild($dir, 'cancel', function () use ($managerId, $eggTransferId) {
        app(StockActions::class)->cancelStockTransfer(
            TenantMembership::withoutTenantScope()->findOrFail($managerId),
            StockTransfer::withoutTenantScope()->findOrFail($eggTransferId),
            ['idempotency_key' => 'transfer-expiry-cancel-egg-cancel', 'reason' => 'truck broke down'],
        );
    });
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/cancel.go");
    $blocked = stockRaceWaitBlocked($dir, 'cancel');
    $wait = $eggExpiry->timestamp - time() + 1;
    if ($wait > 0) {
        sleep($wait);
    }
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($cancel, $status);
    $result = (string) @file_get_contents("{$dir}/cancel.txt");
    DB::beginTransaction();

    $eggAlert = DB::table('stock_alerts')->where('branch_id', $branchId)->where('ingredient_id', $eggId)->sole();
    expect($blocked)->toBeTrue()
        ->and($result)->toBe('done')
        ->and($eggAlert->status)->toBe('open')
        ->and((int) $eggAlert->opened_available_milli)->toBe(0);
});

/** Ordered PO for 1,000g rice in the race world; returns [poId, lineId]. */
function purchasingRaceOrder($manager, $branch, $rice, string $tag): array
{
    $actions = app(StockActions::class);
    $supplier = $actions->createSupplier($manager, [
        'name' => 'Race Supplier '.$tag, 'idempotency_key' => 'po-race-supplier-'.$tag,
    ]);
    $po = $actions->createPurchaseOrder($manager, $branch, $supplier, [
        ['ingredient_id' => $rice->id, 'ordered_milli' => 1_000_000, 'unit_price_micro' => 4_600_000],
    ], ['idempotency_key' => 'po-race-'.$tag]);
    $actions->orderPurchaseOrder($manager, $po, ['idempotency_key' => 'po-race-order-'.$tag]);

    return [$po->id, $po->lines->sole()->id];
}

test('concurrent goods receipts competing for the remaining quantity: exactly one wins, never over-receive', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    [$poId, $lineId] = purchasingRaceOrder($manager, $branch, $rice, 'compete');
    $managerId = $manager->id;
    $receive = fn (string $key) => function () use ($managerId, $poId, $lineId, $key) {
        app(StockActions::class)->receivePurchaseOrder(
            TenantMembership::query()->findOrFail($managerId),
            PurchaseOrder::withoutTenantScope()->findOrFail($poId),
            [['purchase_order_line_id' => $lineId, 'accepted_milli' => 1_000_000]],
            ['idempotency_key' => $key],
        );
    };
    [$results, $blocked] = stockRaceTwoWriters(
        $poId, $receive('gr-race-1'), $receive('gr-race-2'), 'purchase_orders',
    );

    expect($blocked)->toBe([true, true])
        ->and(collect($results)->filter(fn ($r) => $r === 'done')->count())->toBe(1)
        ->and(DB::table('goods_receipts')->count())->toBe(1)
        ->and(DB::table('stock_batches')->where('source_type', 'purchase')->count())->toBe(1)
        ->and((int) DB::table('purchase_order_lines')->where('id', $lineId)->value('received_milli'))->toBe(1_000_000)
        ->and(DB::table('purchase_orders')->where('id', $poId)->value('status'))->toBe('received');
});

test('concurrent same-key goods receipt posts exactly once', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    [$poId, $lineId] = purchasingRaceOrder($manager, $branch, $rice, 'samekey');
    $managerId = $manager->id;
    $receive = fn () => function () use ($managerId, $poId, $lineId) {
        app(StockActions::class)->receivePurchaseOrder(
            TenantMembership::query()->findOrFail($managerId),
            PurchaseOrder::withoutTenantScope()->findOrFail($poId),
            [['purchase_order_line_id' => $lineId, 'accepted_milli' => 400_000, 'damaged_milli' => 100_000]],
            ['idempotency_key' => 'gr-race-same'],
        );
    };
    [$results, $blocked] = stockRaceTwoWriters($poId, $receive(), $receive(), 'purchase_orders');

    expect($blocked)->toBe([true, true])
        ->and($results)->toBe(['done', 'done'])
        ->and(DB::table('goods_receipts')->count())->toBe(1)
        ->and(DB::table('stock_batches')->where('source_type', 'purchase')->count())->toBe(1)
        ->and(DB::table('supplier_credit_ledger')->count())->toBe(1)
        ->and((int) DB::table('purchase_order_lines')->where('id', $lineId)->value('received_milli'))->toBe(400_000);
});

test('concurrent goods receipt and PO cancel: exactly one wins', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    [$poId, $lineId] = purchasingRaceOrder($manager, $branch, $rice, 'cancel');
    $managerId = $manager->id;
    [$results, $blocked] = stockRaceTwoWriters($poId,
        function () use ($managerId, $poId, $lineId) {
            app(StockActions::class)->receivePurchaseOrder(
                TenantMembership::query()->findOrFail($managerId),
                PurchaseOrder::withoutTenantScope()->findOrFail($poId),
                [['purchase_order_line_id' => $lineId, 'accepted_milli' => 1_000_000]],
                ['idempotency_key' => 'gr-race-cancel-receive'],
            );
        },
        function () use ($managerId, $poId) {
            app(StockActions::class)->cancelPurchaseOrder(
                TenantMembership::query()->findOrFail($managerId),
                PurchaseOrder::withoutTenantScope()->findOrFail($poId),
                ['idempotency_key' => 'gr-race-cancel', 'reason' => 'changed mind'],
            );
        },
        'purchase_orders',
    );

    $status = DB::table('purchase_orders')->where('id', $poId)->value('status');
    expect($blocked)->toBe([true, true])
        ->and(collect($results)->filter(fn ($r) => $r === 'done')->count())->toBe(1);
    if ($status === 'received') {
        expect(DB::table('stock_batches')->where('source_type', 'purchase')->count())->toBe(1);
    } else {
        expect($status)->toBe('cancelled')
            ->and(DB::table('stock_batches')->where('source_type', 'purchase')->count())->toBe(0)
            ->and(DB::table('goods_receipts')->count())->toBe(0);
    }
});

/** Draft PO for 1,000g rice in the race world; returns [poId, lineId]. */
function purchasingRaceDraft($manager, $branch, $rice, string $tag): array
{
    $actions = app(StockActions::class);
    $supplier = $actions->createSupplier($manager, [
        'name' => 'Race Draft Supplier '.$tag, 'idempotency_key' => 'po-race-draft-supplier-'.$tag,
    ]);
    $po = $actions->createPurchaseOrder($manager, $branch, $supplier, [
        ['ingredient_id' => $rice->id, 'ordered_milli' => 1_000_000, 'unit_price_micro' => 4_600_000],
    ], ['idempotency_key' => 'po-race-draft-'.$tag]);

    return [$po->id, $po->lines->sole()->id];
}

/**
 * Race a bulk PO-line mutation against an ordering transaction
 * that has already flipped the PO to ordered but not committed.
 * The line trigger must lock the parent row, block behind the
 * ordering transaction (pg_blocking_pids), then re-read the
 * ordered status and reject — never pass on the stale draft
 * snapshot. Returns [mutator result, blocked flag].
 */
function purchasingLineRaceAgainstOrdering(int $poId, callable $mutate): array
{
    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-po-line-race-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $holder = stockRaceChild($dir, 'holder', function () use ($dir, $poId) {
        DB::beginTransaction();
        DB::table('purchase_orders')->where('id', $poId)->lockForUpdate()->first();
        DB::table('purchase_orders')->where('id', $poId)->update([
            'status' => 'ordered', 'ordered_at' => now(),
        ]);
        file_put_contents("{$dir}/locked", '1');
        stockRaceWaitFile("{$dir}/release");
        DB::commit();
    });
    $mutator = stockRaceChild($dir, 'mutator', $mutate);
    DB::reconnect();
    touch("{$dir}/holder.go");
    stockRaceWaitFile("{$dir}/locked");
    touch("{$dir}/mutator.go");
    $blocked = stockRaceWaitBlocked($dir, 'mutator');
    touch("{$dir}/release");
    pcntl_waitpid($holder, $status);
    pcntl_waitpid($mutator, $status);
    $result = (string) @file_get_contents("{$dir}/mutator.txt");
    DB::beginTransaction();

    return [$result, $blocked];
}

test('bulk PO line insert racing ordering blocks on the parent lock and is rejected', function () {
    [$tenant, $branch, , $manager, $rice] = stockRaceWorld();
    $egg = app(RecipeActions::class)->createIngredient($manager, ['name_en' => 'Egg', 'canonical_unit' => 'pcs']);
    [$poId] = purchasingRaceDraft($manager, $branch, $rice, 'insert');
    [$tenantId, $eggId] = [$tenant->id, $egg->id];

    [$result, $blocked] = purchasingLineRaceAgainstOrdering($poId, function () use ($tenantId, $poId, $eggId) {
        DB::table('purchase_order_lines')->insert([
            'tenant_id' => $tenantId, 'purchase_order_id' => $poId,
            'ingredient_id' => $eggId, 'ordered_milli' => 1_000,
            'unit_price_micro' => 1_000_000, 'line_value_paisa' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    expect($blocked)->toBeTrue()
        ->and($result)->toStartWith('error:')
        ->and(DB::table('purchase_orders')->where('id', $poId)->value('status'))->toBe('ordered')
        ->and(DB::table('purchase_order_lines')->where('purchase_order_id', $poId)->count())->toBe(1);
});

test('bulk PO line delete racing ordering blocks on the parent lock and is rejected', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    [$poId, $lineId] = purchasingRaceDraft($manager, $branch, $rice, 'delete');

    [$result, $blocked] = purchasingLineRaceAgainstOrdering($poId, function () use ($lineId) {
        DB::table('purchase_order_lines')->where('id', $lineId)->delete();
    });

    expect($blocked)->toBeTrue()
        ->and($result)->toStartWith('error:')
        ->and(DB::table('purchase_orders')->where('id', $poId)->value('status'))->toBe('ordered')
        ->and(DB::table('purchase_order_lines')->where('id', $lineId)->exists())->toBeTrue();
});

/** Receive the race PO fully; returns [receiptLineId, supplierId]. */
function purchasingRaceReceive($manager, int $poId, int $lineId, string $tag, int $accepted = 1_000_000, int $damaged = 0): array
{
    $receipt = app(StockActions::class)->receivePurchaseOrder(
        $manager,
        PurchaseOrder::withoutTenantScope()->findOrFail($poId),
        [['purchase_order_line_id' => $lineId, 'accepted_milli' => $accepted, 'damaged_milli' => $damaged]],
        ['idempotency_key' => 'gr-race-'.$tag],
    );

    return [$receipt->lines->sole()->id, (int) DB::table('purchase_orders')->where('id', $poId)->value('supplier_id')];
}

test('concurrent supplier returns competing for the accepted quantity: exactly one wins', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    [$poId, $lineId] = purchasingRaceOrder($manager, $branch, $rice, 'ret-compete');
    [$receiptLineId] = purchasingRaceReceive($manager, $poId, $lineId, 'ret-compete');
    $managerId = $manager->id;
    $return = fn (string $key) => function () use ($managerId, $receiptLineId, $key) {
        app(StockActions::class)->recordSupplierReturn(
            TenantMembership::query()->findOrFail($managerId),
            GoodsReceiptLine::withoutTenantScope()->findOrFail($receiptLineId),
            ['quantity_milli' => 600_000, 'reason' => 'claim', 'idempotency_key' => $key],
        );
    };
    [$results, $blocked] = stockRaceTwoWriters($poId, $return('ret-race-1'), $return('ret-race-2'), 'purchase_orders');

    expect($blocked)->toBe([true, true])
        ->and(collect($results)->filter(fn ($r) => $r === 'done')->count())->toBe(1)
        ->and(DB::table('supplier_returns')->count())->toBe(1)
        ->and((int) DB::table('purchase_order_lines')->where('id', $lineId)->value('returned_milli'))->toBe(600_000)
        ->and((int) DB::table('stock_batches')->where('source_type', 'purchase')->value('remaining_milli'))->toBe(400_000)
        ->and(DB::table('supplier_credit_ledger')->where('entry_type', 'credit_grant')->count())->toBe(1)
        ->and((int) DB::table('supplier_credit_ledger')->sum('amount_paisa'))->toBe(2_760);
});

test('concurrent same-key supplier return posts exactly once', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    [$poId, $lineId] = purchasingRaceOrder($manager, $branch, $rice, 'ret-samekey');
    [$receiptLineId] = purchasingRaceReceive($manager, $poId, $lineId, 'ret-samekey');
    $managerId = $manager->id;
    $return = fn () => function () use ($managerId, $receiptLineId) {
        app(StockActions::class)->recordSupplierReturn(
            TenantMembership::query()->findOrFail($managerId),
            GoodsReceiptLine::withoutTenantScope()->findOrFail($receiptLineId),
            ['quantity_milli' => 400_000, 'reason' => 'claim', 'idempotency_key' => 'ret-race-same'],
        );
    };
    [$results, $blocked] = stockRaceTwoWriters($poId, $return(), $return(), 'purchase_orders');

    expect($blocked)->toBe([true, true])
        ->and($results)->toBe(['done', 'done'])
        ->and(DB::table('supplier_returns')->count())->toBe(1)
        ->and(DB::table('stock_movements')->where('type', 'return')->count())->toBe(1)
        ->and(DB::table('supplier_credit_ledger')->count())->toBe(1)
        ->and((int) DB::table('stock_batches')->where('source_type', 'purchase')->value('remaining_milli'))->toBe(600_000);
});

test('concurrent credit applications cannot both spend one balance', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    [$poId, $lineId] = purchasingRaceOrder($manager, $branch, $rice, 'cred-compete');
    [, $supplierId] = purchasingRaceReceive($manager, $poId, $lineId, 'cred-compete', 400_000, 600_000);
    // Damaged credit: 600g of 1kg @ ৳46.00 = 2,760 paisa.
    $managerId = $manager->id;
    // The payable is the race PO itself (gross 4,600); the
    // 2,760 balance is what the two applications compete for.
    $apply = fn (string $key) => function () use ($managerId, $poId, $key) {
        app(StockActions::class)->applySupplierCredit(
            TenantMembership::query()->findOrFail($managerId),
            PurchaseOrder::withoutTenantScope()->findOrFail($poId),
            ['amount_paisa' => 2_000, 'idempotency_key' => $key],
        );
    };
    [$results, $blocked] = stockRaceTwoWriters(
        $supplierId, $apply('cred-race-1'), $apply('cred-race-2'), 'suppliers',
    );

    expect($blocked)->toBe([true, true])
        ->and(collect($results)->filter(fn ($r) => $r === 'done')->count())->toBe(1)
        ->and(DB::table('supplier_credit_ledger')->where('entry_type', 'credit_applied')->count())->toBe(1)
        ->and(app(StockActions::class)->supplierCreditBalancePaisa(
            Supplier::withoutTenantScope()->findOrFail($supplierId),
        ))->toBe(760);
});

test('concurrent credit reversals cannot exceed the unreversed remainder', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    [$poId, $lineId] = purchasingRaceOrder($manager, $branch, $rice, 'cred-rev');
    [, $supplierId] = purchasingRaceReceive($manager, $poId, $lineId, 'cred-rev', 400_000, 600_000);
    $applied = app(StockActions::class)->applySupplierCredit(
        $manager,
        PurchaseOrder::withoutTenantScope()->findOrFail($poId),
        ['amount_paisa' => 2_000, 'idempotency_key' => 'cred-rev-apply'],
    );
    $managerId = $manager->id;
    $appliedId = $applied->id;
    $reverse = fn (string $key) => function () use ($managerId, $appliedId, $key) {
        app(StockActions::class)->reverseSupplierCredit(
            TenantMembership::query()->findOrFail($managerId),
            SupplierCreditLedgerEntry::withoutTenantScope()->findOrFail($appliedId),
            ['amount_paisa' => 1_500, 'reason' => 'bounced', 'idempotency_key' => $key],
        );
    };
    [$results, $blocked] = stockRaceTwoWriters(
        $supplierId, $reverse('cred-rev-1'), $reverse('cred-rev-2'), 'suppliers',
    );

    expect($blocked)->toBe([true, true])
        ->and(collect($results)->filter(fn ($r) => $r === 'done')->count())->toBe(1)
        ->and(DB::table('supplier_credit_ledger')->where('entry_type', 'credit_reversed')->count())->toBe(1)
        ->and(app(StockActions::class)->supplierCreditBalancePaisa(
            Supplier::withoutTenantScope()->findOrFail($supplierId),
        ))->toBe(2_260);
});

test('supplier return and waste competing for the last batch never over-consume', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    [$poId, $lineId] = purchasingRaceOrder($manager, $branch, $rice, 'ret-waste');
    [$receiptLineId] = purchasingRaceReceive($manager, $poId, $lineId, 'ret-waste');
    $batchId = (int) DB::table('stock_batches')->where('source_type', 'purchase')->value('id');
    [$managerId, $branchId, $riceId] = [$manager->id, $branch->id, $rice->id];
    [$results, $blocked] = stockRaceTwoWriters($batchId,
        function () use ($managerId, $receiptLineId) {
            app(StockActions::class)->recordSupplierReturn(
                TenantMembership::query()->findOrFail($managerId),
                GoodsReceiptLine::withoutTenantScope()->findOrFail($receiptLineId),
                ['quantity_milli' => 600_000, 'reason' => 'claim', 'idempotency_key' => 'ret-race-waste'],
            );
        },
        function () use ($managerId, $branchId, $riceId) {
            app(StockActions::class)->recordMovement(
                TenantMembership::query()->findOrFail($managerId),
                Branch::withoutTenantScope()->findOrFail($branchId),
                Ingredient::withoutTenantScope()->findOrFail($riceId),
                ['type' => 'waste', 'quantity_milli' => 600_000, 'reason' => 'dropped', 'idempotency_key' => 'ret-race-waste-waste'],
            );
        },
    );

    // Return always lands: physical if it wins, split
    // physical/consumed if waste landed first. Waste only
    // lands when it wins. Stock never goes negative and the
    // return split always sums to the returned quantity.
    $return = DB::table('supplier_returns')->sole();
    expect($blocked)->toBe([true, true])
        ->and($results[0])->toBe('done')
        ->and((int) $return->physical_milli + (int) $return->consumed_milli)->toBe(600_000)
        ->and((int) DB::table('stock_batches')->where('id', $batchId)->value('remaining_milli'))
        ->toBe($results[1] === 'done' ? 0 : 400_000);
});

test('concurrent period closes produce exactly one cost snapshot set', function () {
    [, $branch, , $manager, $rice] = stockRaceWorld();
    // Close yesterday: an unended business date cannot close.
    $period = CarbonImmutable::parse(BusinessDate::forBranch($branch))->subDay()->toDateString();
    Carbon::setTestNow(Carbon::parse($period.' 12:00:00', 'Asia/Dhaka'));
    try {
        app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
            'quantity_milli' => 1_000_000,
            'batch_value_paisa' => 5_000,
            'source_type' => 'opening',
            'idempotency_key' => 'fc-close-race-batch',
        ]);
    } finally {
        Carbon::setTestNow();
    }
    [$managerId, $branchId] = [$manager->id, $branch->id];
    $close = fn () => function () use ($managerId, $branchId, $period) {
        app(FoodCostReportService::class)->closePeriod(
            TenantMembership::query()->findOrFail($managerId),
            Branch::withoutTenantScope()->findOrFail($branchId),
            $period,
            $period,
        );
    };
    // Holder locks the branch row; both closes must prove
    // lock contention, then exactly one snapshot set exists
    // and the loser returns the winner's set.
    [$results, $blocked] = stockRaceTwoWriters($branchId, $close(), $close(), 'branches');

    expect($blocked)->toBe([true, true])
        ->and($results)->toBe(['done', 'done'])
        ->and(DB::table('cost_snapshots')->count())->toBe(1)
        ->and(DB::table('food_cost_period_closes')->count())->toBe(1)
        ->and((int) DB::table('cost_snapshots')->value('reference_cost_micro'))->toBe(5_000_000);
});

test('period close capture does not tear when a late price correction commits mid-close', function () {
    [, $branch, $product, $manager, $rice] = stockRaceWorld();
    $period = CarbonImmutable::parse(BusinessDate::forBranch($branch))->subDay()->toDateString();
    Carbon::setTestNow(Carbon::parse($period.' 12:00:00', 'Asia/Dhaka'));
    try {
        app(StockActions::class)->receiveBatch($manager, $branch, $rice, [
            'quantity_milli' => 600_000,
            'batch_value_paisa' => 3_000,
            'source_type' => 'opening',
            'idempotency_key' => 'fc-close-tear-batch',
        ]);
        $itemId = stockRaceReadyItem($branch, $product);
        app(KitchenActions::class)->serveItem(
            KitchenTicketItem::withoutTenantScope()->findOrFail($itemId),
        );
        $supplier = app(StockActions::class)->createSupplier($manager, [
            'name' => 'Tear Supplier', 'idempotency_key' => 'fc-close-tear-supplier',
        ]);
        $historyId = DB::table('purchase_price_history')->insertGetId([
            'tenant_id' => $manager->tenant_id,
            'ingredient_id' => $rice->id,
            'supplier_id' => $supplier->id,
            'unit_cost_micro' => 5_000_000,
            'effective_at' => Carbon::parse($period.' 10:00:00', 'Asia/Dhaka')->utc(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    } finally {
        Carbon::setTestNow();
    }
    [$managerId, $branchId, $riceId, $supplierId, $tenantId] = [
        $manager->id, $branch->id, $rice->id, $supplier->id, $manager->tenant_id,
    ];

    // Pause the close inside its marker insert (after the
    // coverage report and movement capture, before the
    // snapshot reference is read) on an advisory lock the
    // parent holds, then commit a late price correction
    // effective in the closing period while it is paused.
    DB::statement(<<<'SQL'
        CREATE OR REPLACE FUNCTION fc_close_tear_pause() RETURNS trigger AS $$
        BEGIN
            PERFORM pg_advisory_xact_lock(520037);
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql
        SQL);
    DB::statement('CREATE TRIGGER fc_close_tear_pause BEFORE INSERT ON food_cost_period_closes '
        .'FOR EACH ROW EXECUTE FUNCTION fc_close_tear_pause()');

    DB::commit();
    DB::disconnect();
    $dir = sys_get_temp_dir().'/dinevara-fc-close-tear-'.getmypid().'-'.uniqid();
    mkdir($dir, 0777, true);
    $close = stockRaceChild($dir, 'close', function () use ($managerId, $branchId, $period) {
        app(FoodCostReportService::class)->closePeriod(
            TenantMembership::query()->findOrFail($managerId),
            Branch::withoutTenantScope()->findOrFail($branchId),
            $period,
            $period,
        );
    });
    DB::reconnect();
    DB::beginTransaction();
    DB::selectOne('SELECT pg_advisory_xact_lock(520037)');
    touch("{$dir}/close.go");
    $blocked = stockRaceWaitBlocked($dir, 'close');
    // Separate the marker's computed_at second from the
    // correction's created_at second.
    sleep(2);
    DB::table('purchase_price_history')->insert([
        'tenant_id' => $tenantId,
        'ingredient_id' => $riceId,
        'supplier_id' => $supplierId,
        'unit_cost_micro' => 9_000_000,
        'effective_at' => Carbon::parse($period.' 11:00:00', 'Asia/Dhaka')->utc(),
        'correction_of_id' => $historyId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::commit();
    pcntl_waitpid($close, $status);
    $result = (string) @file_get_contents("{$dir}/close.txt");
    DB::beginTransaction();
    DB::statement('DROP TRIGGER IF EXISTS fc_close_tear_pause ON food_cost_period_closes');
    DB::statement('DROP FUNCTION IF EXISTS fc_close_tear_pause()');

    $marker = DB::table('food_cost_period_closes')->sole();
    $snapshot = DB::table('cost_snapshots')->sole();
    $correction = DB::table('purchase_price_history')->where('correction_of_id', $historyId)->sole();
    $report = app(FoodCostReportService::class)->report(
        TenantMembership::query()->findOrFail($managerId),
        Branch::withoutTenantScope()->findOrFail($branchId),
        $period,
        $period,
    );

    // One capture instant: either the close captured the
    // pre-correction state (old reference, computed before
    // the correction landed) or it recaptured after the
    // correction (new reference, computed after it). A
    // marker computed before the correction carrying the
    // corrected reference is a torn capture.
    expect($blocked)->toBeTrue()
        ->and($result)->toBe('done')
        ->and((int) $snapshot->reference_cost_micro)->toBeIn([5_000_000, 9_000_000])
        ->and(
            ((int) $snapshot->reference_cost_micro === 5_000_000
                && $marker->computed_at < $correction->created_at)
            || ((int) $snapshot->reference_cost_micro === 9_000_000
                && $marker->computed_at >= $correction->created_at)
        )->toBeTrue()
        ->and($report['ingredients'][$riceId]['reference_cost_micro'])
        ->toBe((int) $snapshot->reference_cost_micro)
        ->and($report['costs']['theoretical_cost_paisa'])
        ->toBe((int) $snapshot->reference_cost_micro === 5_000_000 ? 3_000 : 5_400);
});
