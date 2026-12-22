<?php

use App\Modules\Floor\Models\DiningTable;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Livewire\QrMenu;
use App\Modules\Ordering\Livewire\QrTracking;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\ServiceRequest;
use App\Modules\Ordering\QrGuestBinding;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\Models\TenantSetting;
use Database\Seeders\ScreenshotSeeder;
use Livewire\Livewire;

function qrTable(): DiningTable
{
    return DiningTable::withoutTenantScope()->where('name', 'T1')->orderBy('id')->firstOrFail();
}

function qrGuestSession(DiningTable $table): void
{
    QrGuestBinding::bind(Tenant::findOrFail($table->tenant_id), $table);
}

test('qr link requires a valid table token', function () {
    $this->seed(ScreenshotSeeder::class);
    $table = qrTable();

    $this->get("/t/dhaka-darbar/{$table->id}")->assertForbidden();
    $this->get("/t/dhaka-darbar/{$table->id}?k=wrong-token")->assertForbidden();
    $this->get("/t/dhaka-darbar/{$table->id}?k=demo-t1")->assertOk()->assertSee('মাটন কাচ্চি বিরিয়ানি');
});

test('qr guest orders with modifiers, idempotently, and tracks progress', function () {
    $this->seed(ScreenshotSeeder::class);
    $table = qrTable();
    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();
    $egg = Modifier::withoutTenantScope()->where('name_en', 'Extra egg')->orderBy('id')->firstOrFail();

    qrGuestSession($table);
    $component = Livewire::test(QrMenu::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id])
        ->call('selectProduct', $kacchi->id)
        ->set('selectedModifiers', [$egg->id])
        ->set('selectedQty', 2)
        ->call('addToCart')
        ->call('submitOrder')
        ->assertRedirect();

    $order = Order::withoutTenantScope()->where('channel', 'qr')->firstOrFail();
    expect($order->items)->toHaveCount(1)
        ->and($order->items->first()->qty)->toBe(2)
        ->and($order->items->first()->unit_price_minor_snapshot)->toBe(45000 + 3000)
        ->and($order->kitchenTickets()->count())->toBe(1)
        ->and($order->tableSession)->not->toBeNull()
        ->and($order->tableSession->source)->toBe('qr');

    // Double submit with the same cart/idempotency key creates no second order.
    $component->call('submitOrder');
    expect(Order::withoutTenantScope()->where('channel', 'qr')->count())->toBe(1);

    // Tracking shows the order and its kitchen progress.
    Livewire::test(QrTracking::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id, 'order' => $order->id])
        ->assertSee('মাটন কাচ্চি বিরিয়ানি')
        ->assertSee('রান্নাঘরে পৌঁছেছে');
});

test('waiter call and bill request are idempotent while open', function () {
    $this->seed(ScreenshotSeeder::class);
    $table = qrTable();

    qrGuestSession($table);
    qrGuestSession($table);
    $component = Livewire::test(QrMenu::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id])
        ->call('callWaiter')
        ->call('callWaiter')
        ->call('requestBill')
        ->call('requestBill');

    expect(ServiceRequest::withoutTenantScope()->where('type', 'waiter')->count())->toBe(1)
        ->and(ServiceRequest::withoutTenantScope()->where('type', 'bill')->count())->toBe(1)
        ->and($table->fresh()->activeSession()->status)->toBe('bill_requested');
});

test('qr ordering waits for staff when auto-open is off', function () {
    $this->seed(ScreenshotSeeder::class);
    $table = qrTable();
    TenantSetting::withoutTenantScope()->where('key', 'qr_auto_open_sessions')->update(['value' => ['v' => false]]);
    $kacchi = Product::withoutTenantScope()->where('name_en', 'Mutton Kacchi Biryani')->orderBy('id')->firstOrFail();

    qrGuestSession($table);
    Livewire::test(QrMenu::class, ['tenant' => 'dhaka-darbar', 'table' => $table->id])
        ->call('selectProduct', $kacchi->id)
        ->call('addToCart')
        ->call('submitOrder')
        ->assertSee('টেবিল এখনো খোলা হয়নি');

    expect(Order::withoutTenantScope()->where('channel', 'qr')->count())->toBe(0);
});

test('qr token rotation invalidates the old link', function () {
    $this->seed(ScreenshotSeeder::class);
    $table = qrTable();

    $newToken = $table->generateQrToken();

    $this->get("/t/dhaka-darbar/{$table->id}?k=demo-t1")->assertForbidden();
    $this->get("/t/dhaka-darbar/{$table->id}?k={$newToken}")->assertOk();
});
