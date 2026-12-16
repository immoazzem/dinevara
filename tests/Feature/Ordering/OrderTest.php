<?php

use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\ModifierGroup;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\OrderActions;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Models\Order;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function orderWorld(): array
{
    $tenant = Tenant::factory()->create();
    $branch = $tenant->branches()->create(['name' => 'Main', 'slug' => 'main', 'is_active' => true]);
    app(TenantContext::class)->set($tenant);
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);
    $biryani = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name_en' => 'Chicken Biryani', 'price_minor' => 28000, 'station' => 'kitchen']);
    $kebab = Product::factory()->create(['tenant_id' => $tenant->id, 'category_id' => $category->id, 'name_en' => 'Seekh Kebab', 'price_minor' => 38000, 'station' => 'grill']);

    return [$tenant, $branch, $biryani, $kebab];
}

test('placing an order prices server-side, snapshots items and fires station tickets', function () {
    [, $branch, $biryani, $kebab] = orderWorld();

    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 2],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid());

    expect($order->subtotalMinor())->toBe(28000 * 2 + 38000)
        ->and($order->items)->toHaveCount(2)
        ->and($order->kitchenTickets)->toHaveCount(2)
        ->and($order->kitchenTickets->pluck('station')->sort()->values()->all())->toBe(['grill', 'kitchen'])
        ->and($order->items->first()->name_snapshot_en)->toBe('Chicken Biryani');

    // Menu edits never rewrite order history.
    $biryani->update(['price_minor' => 99900, 'name_en' => 'Renamed']);
    expect($order->fresh()->items->first()->unit_price_minor_snapshot)->toBe(28000)
        ->and($order->fresh()->items->first()->name_snapshot_en)->toBe('Chicken Biryani');
});

test('the same idempotency key returns the original order', function () {
    [, $branch, $biryani] = orderWorld();
    $key = (string) Str::uuid();

    $first = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], $key);
    $second = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 5]], $key);

    expect($second->id)->toBe($first->id)
        ->and(Order::query()->count())->toBe(1)
        ->and($second->subtotalMinor())->toBe(28000);
});

test('unavailable products and closed sessions are rejected', function () {
    [$tenant, $branch, $biryani] = orderWorld();
    $biryani->update(['is_available' => false]);

    expect(fn () => app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid()))
        ->toThrow(ValidationException::class);

    $biryani->update(['is_available' => true]);
    $table = DiningTable::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'T1']);
    $session = app(TableSessionActions::class)->open($table, 2, null);
    app(TableSessionActions::class)->close($session, null);

    expect(fn () => app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh()))
        ->toThrow(ValidationException::class);
});

test('modifier snapshots are stored on order items', function () {
    [$tenant, $branch, $biryani] = orderWorld();
    $group = ModifierGroup::create(['tenant_id' => $tenant->id, 'product_id' => $biryani->id, 'name_en' => 'Extras', 'name_bn' => 'অতিরিক্ত', 'max_select' => 2]);
    $egg = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'Extra egg', 'name_bn' => 'ডিম', 'price_delta_minor' => 3000]);

    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1, 'modifiers' => [$egg->id]],
    ], (string) Str::uuid());

    expect($order->subtotalMinor())->toBe(31000)
        ->and($order->items->first()->modifiers->first()->name_snapshot)->toBe('Extra egg')
        ->and($order->items->first()->modifiers->first()->price_delta_minor_snapshot)->toBe(3000);
});

test('stale version writes are rejected with a refresh prompt', function () {
    [, $branch, $biryani] = orderWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid());

    $accepted = app(OrderActions::class)->accept($order, $order->version);
    expect($accepted->order_status)->toBe('accepted');

    expect(fn () => app(OrderActions::class)->complete($order, $order->version))
        ->toThrow(ValidationException::class);
});

test('voiding an item excludes it from the subtotal and is audited', function () {
    [, $branch, $biryani, $kebab] = orderWorld();
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid());

    $kebabItem = $order->items->firstWhere('name_snapshot_en', 'Seekh Kebab');
    app(OrderActions::class)->voidItem($kebabItem, 'guest changed mind');

    expect($order->fresh()->subtotalMinor())->toBe(28000)
        ->and($order->fresh()->events()->where('event', 'item_voided')->exists())->toBeTrue();
});

test('merging sessions moves their orders', function () {
    [$tenant, $branch, $biryani] = orderWorld();
    $actions = app(TableSessionActions::class);
    $t1 = DiningTable::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'T1']);
    $t2 = DiningTable::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => 'T2']);
    $a = $actions->open($t1, 2, null);
    $b = $actions->open($t2, 2, null);

    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $a);
    $actions->merge($a, $b, null);

    expect($order->fresh()->table_session_id)->toBe($b->id);
});

test('orders are tenant isolated', function () {
    [, $branch, $biryani] = orderWorld();
    app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid());

    $tenantB = Tenant::factory()->create();
    app(TenantContext::class)->set($tenantB);

    expect(Order::query()->count())->toBe(0);
});
