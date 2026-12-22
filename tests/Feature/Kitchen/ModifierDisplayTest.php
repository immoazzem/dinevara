<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Kitchen\Livewire\KitchenDisplay;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\ModifierGroup;
use App\Modules\Ordering\Actions\PlaceOrder;
use Illuminate\Support\Str;
use Livewire\Livewire;

function modifierOrder(): array
{
    [$tenant, $branch, $biryani] = orderWorld();
    $group = ModifierGroup::create(['tenant_id' => $tenant->id, 'product_id' => $biryani->id, 'name_en' => 'Extras', 'name_bn' => 'অতিরিক্ত', 'max_select' => 2]);
    $egg = Modifier::create(['tenant_id' => $tenant->id, 'modifier_group_id' => $group->id, 'name_en' => 'Extra egg', 'name_bn' => 'অতিরিক্ত ডিম', 'price_delta_minor' => 3000]);

    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1, 'modifiers' => [$egg->id], 'note' => 'Less spicy'],
    ], (string) Str::uuid());

    return [$tenant, $branch, $biryani, $egg, $order];
}

test('kitchen display shows selected modifiers and preparation notes', function () {
    [$tenant, $branch, , , $order] = modifierOrder();
    actAsKitchen($tenant, $branch);

    Livewire::test(KitchenDisplay::class)
        ->assertSee('Order #'.$order->id)
        ->assertSee('অতিরিক্ত ডিম')
        ->assertSee('Less spicy');
});

test('printed KOT shows selected modifiers and preparation notes', function () {
    [, , , , $order] = modifierOrder();
    $ticket = $order->kitchenTickets->first();

    $html = view('print.kot', ['ticket' => $ticket->load('items.orderItem.modifiers', 'tableSession.table')])->render();

    expect($html)->toContain('অতিরিক্ত ডিম')
        ->and($html)->toContain('Less spicy');
});

test('invoice lines and receipt show modifier details with prices', function () {
    [, , , , $order] = modifierOrder();
    $invoice = app(BillingActions::class)->issueForOrder($order);

    $line = $invoice->lines->first();
    // toEqual: jsonb storage does not preserve key order.
    expect($line->modifiers_snapshot)->toEqual([
        ['name_en' => 'Extra egg', 'name_bn' => 'অতিরিক্ত ডিম', 'price_delta_minor' => 3000],
    ])->and($invoice->subtotal_minor)->toBe(31000); // 28000 + 3000

    $html = view('print.receipt', ['invoice' => $invoice->load('lines', 'allocations.payment')])->render();
    expect($html)->toContain('Extra egg')
        ->and($html)->toContain('30.00');
});

test('historical modifier snapshots survive menu renames and price changes', function () {
    [, , , $egg, $order] = modifierOrder();
    $invoice = app(BillingActions::class)->issueForOrder($order);

    $egg->update(['name_en' => 'Renamed egg', 'name_bn' => 'নাম বদল', 'price_delta_minor' => 9900]);

    $ticket = $order->kitchenTickets->first();
    $kot = view('print.kot', ['ticket' => $ticket->load('items.orderItem.modifiers', 'tableSession.table')])->render();
    $receipt = view('print.receipt', ['invoice' => $invoice->fresh()->load('lines', 'allocations.payment')])->render();

    expect($kot)->toContain('অতিরিক্ত ডিম')
        ->and($kot)->not->toContain('নাম বদল')
        ->and($receipt)->toContain('Extra egg')
        ->and($receipt)->not->toContain('Renamed egg')
        ->and($invoice->fresh()->lines->first()->modifiers_snapshot[0]['price_delta_minor'])->toBe(3000);
});
