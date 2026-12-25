<?php

namespace App\Modules\Ordering\Actions;

use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Inventory\Actions\RecipeActions;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Menu\Services\MenuService;
use App\Modules\Ordering\Events\OrderPlaced;
use App\Modules\Ordering\Models\DeliveryZone;
use App\Modules\Ordering\Models\Order;
use App\Support\BusinessDate;
use App\Support\OutboxRecorder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Place an order (spec 8.8): server-authoritative pricing, item
 * snapshots, tenant-scoped idempotency, one transaction creating the
 * order, its items and one kitchen ticket per station. Re-submitting
 * the same idempotency key returns the original order.
 */
class PlaceOrder
{
    public function __construct(
        private readonly MenuService $menu,
        private readonly KitchenActions $kitchen,
        private readonly OutboxRecorder $outbox,
    ) {}

    /**
     * @param  array<int, array{product_id: int, qty: int, modifiers?: array<int>, note?: string|null}>  $lines
     */
    public function execute(
        Branch $branch,
        array $lines,
        string $idempotencyKey,
        ?TableSession $session = null,
        ?TenantMembership $actor = null,
        string $channel = 'pos',
        string $type = 'dine_in',
        ?string $guestName = null,
        ?string $guestPhone = null,
        bool $fireToKitchen = true,
        ?Customer $customer = null,
        ?DeliveryZone $deliveryZone = null,
        ?string $deliveryAddress = null,
        ?string $notes = null,
    ): Order {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'An order needs at least one line.']);
        }
        if (count($lines) > 50) {
            throw ValidationException::withMessages(['lines' => 'An order may have at most 50 lines.']);
        }
        foreach ($lines as $line) {
            $qty = (int) $line['qty'];
            if ($qty < 1 || $qty > 100) {
                throw ValidationException::withMessages(['lines' => 'Each line quantity must be between 1 and 100.']);
            }
        }

        $existing = Order::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($branch, $lines, $idempotencyKey, $session, $actor, $channel, $type, $guestName, $guestPhone, $fireToKitchen, $customer, $deliveryZone, $deliveryAddress, $notes) {
                if ($session) {
                    $locked = TableSession::query()->lockForUpdate()->findOrFail($session->id);
                    if (! $locked->isActive()) {
                        throw ValidationException::withMessages(['table_session_id' => 'Table session is not active.']);
                    }
                    if ($locked->branch_id !== $branch->id) {
                        throw ValidationException::withMessages(['table_session_id' => 'Table session belongs to another branch.']);
                    }
                }

                if ($customer !== null && $customer->tenant_id !== $branch->tenant_id) {
                    throw ValidationException::withMessages(['customer_id' => 'Customer belongs to another restaurant.']);
                }

                // Delivery rules (P2C-02): zone must belong to this
                // branch and be active; the priced subtotal must meet
                // the zone minimum before anything is written.
                $deliveryFeeMinor = 0;
                if ($type === 'delivery') {
                    if ($deliveryZone === null || $deliveryZone->branch_id !== $branch->id || ! $deliveryZone->is_active) {
                        throw ValidationException::withMessages(['delivery_zone_id' => 'Please choose a delivery area for this branch.']);
                    }
                    if ($deliveryAddress === null || trim($deliveryAddress) === '') {
                        throw ValidationException::withMessages(['delivery_address' => 'A delivery address is required.']);
                    }
                    $subtotal = 0;
                    foreach ($lines as $line) {
                        $subtotal += $this->menu->priceLine($branch, (int) $line['product_id'], (int) $line['qty'], $line['modifiers'] ?? [])['line_total_minor'];
                    }
                    if ($subtotal < $deliveryZone->min_order_minor) {
                        throw ValidationException::withMessages(['delivery_zone_id' => 'This area needs a minimum order of ৳'.number_format($deliveryZone->min_order_minor / 100, 2).'.']);
                    }
                    $deliveryFeeMinor = $deliveryZone->fee_minor;
                }

                $order = Order::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'table_session_id' => $session?->id,
                    'customer_id' => $customer?->id,
                    'delivery_zone_id' => $type === 'delivery' ? $deliveryZone?->id : null,
                    'delivery_fee_minor' => $deliveryFeeMinor,
                    'delivery_address' => $type === 'delivery' ? $deliveryAddress : null,
                    'tracking_token' => $channel === 'online' ? (string) Str::uuid() : null,
                    'channel' => $channel,
                    'type' => $type,
                    'business_date' => BusinessDate::forBranch($branch),
                    'order_status' => 'placed',
                    'fulfilment_status' => 'queued',
                    'payment_status_cache' => 'unpaid',
                    'idempotency_key' => $idempotencyKey,
                    'placed_by_membership_id' => $actor?->id,
                    'guest_name' => $guestName,
                    'guest_phone' => $guestPhone,
                    'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                    'placed_at' => now(),
                ]);

                // One query resolves every line's recipe snapshot,
                // so the order pins one consistent composition even
                // if a publish commits mid-placement.
                $recipeVersionIds = RecipeActions::publishedVersionIdsFor(
                    $branch->tenant_id,
                    array_map(fn ($line) => (int) $line['product_id'], $lines),
                );

                foreach ($lines as $line) {
                    $priced = $this->menu->priceLine($branch, (int) $line['product_id'], (int) $line['qty'], $line['modifiers'] ?? []);
                    $product = $priced['product'];

                    $item = $order->items()->create([
                        'tenant_id' => $branch->tenant_id,
                        'product_id' => $product->id,
                        'name_snapshot_en' => $product->name_en,
                        'name_snapshot_bn' => $product->name_bn,
                        'unit_price_minor_snapshot' => $priced['unit_price_minor'],
                        'qty' => (int) $line['qty'],
                        'line_total_minor' => $priced['line_total_minor'],
                        'fulfilment_status' => 'queued',
                        // Phase 3: snapshot the published recipe version
                        // at confirmation; null = missing recipe (plan 2.2).
                        'recipe_version_id' => $recipeVersionIds[$product->id] ?? null,
                        'station' => $product->station,
                        'note' => $line['note'] ?? null,
                    ]);

                    foreach ($priced['modifiers'] as $modifier) {
                        $item->modifiers()->create([
                            'tenant_id' => $branch->tenant_id,
                            'modifier_id' => $modifier->id,
                            'name_snapshot' => $modifier->name_en,
                            'name_snapshot_bn' => $modifier->name_bn,
                            'price_delta_minor_snapshot' => $modifier->price_delta_minor,
                        ]);
                    }
                }

                $order->recordEvent('placed', $actor ? 'membership:'.$actor->id : $channel, [
                    'lines' => count($lines),
                    'subtotal_minor' => $order->subtotalMinor(),
                ]);

                if ($fireToKitchen) {
                    $this->kitchen->fire($order);
                }

                $this->outbox->record('order.placed', 'order', (string) $order->id, [
                    'branch_id' => $branch->id,
                    'subtotal_minor' => $order->subtotalMinor(),
                ]);

                OrderPlaced::dispatch($order);

                return $order->fresh(['items.modifiers', 'kitchenTickets.items']);
            });
        } catch (QueryException $e) {
            // Concurrent duplicate submission: the unique idempotency
            // constraint won the race; return the original order.
            $winner = Order::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($winner) {
                return $winner;
            }
            throw $e;
        }
    }
}
