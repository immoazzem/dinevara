<?php

use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Kitchen\Livewire\KitchenDisplay;
use App\Modules\Ordering\Actions\PlaceOrder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

test('kitchen items roll the order fulfilment forward', function () {
    [, $branch, $biryani, $kebab] = orderWorld();
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
    ], (string) Str::uuid());

    $actions = app(KitchenActions::class);
    $biryaniTicketItem = $order->kitchenTickets->firstWhere('station', 'kitchen')->items->first();

    $actions->startItem($biryaniTicketItem);
    expect($order->fresh()->fulfilment_status)->toBe('preparing');

    $actions->readyItem($biryaniTicketItem->fresh());
    expect($order->fresh()->fulfilment_status)->toBe('partially_ready');

    $actions->serveItem($biryaniTicketItem->fresh());
    expect($order->fresh()->fulfilment_status)->toBe('partially_served');

    $kebabTicketItem = $order->kitchenTickets->firstWhere('station', 'grill')->items->first();
    $actions->readyItem($kebabTicketItem);
    $actions->serveItem($kebabTicketItem->fresh());

    expect($order->fresh()->fulfilment_status)->toBe('served')
        ->and($order->fresh()->kitchenTickets->every(fn ($t) => $t->status === 'completed'))->toBeTrue();
});

test('kitchen item transitions are guarded', function () {
    [, $branch, $biryani] = orderWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid());
    $item = $order->kitchenTickets->first()->items->first();

    expect(fn () => app(KitchenActions::class)->serveItem($item))->toThrow(ValidationException::class);
});

test('the kitchen display lists open tickets and advances items', function () {
    [, $branch, $biryani] = orderWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 2]], (string) Str::uuid());
    $item = $order->kitchenTickets->first()->items->first();

    Livewire::test(KitchenDisplay::class)
        ->assertSee('Order #'.$order->id)
        ->call('advance', $item->id)
        ->assertSee('preparing');

    expect($item->fresh()->status)->toBe('preparing');
});
