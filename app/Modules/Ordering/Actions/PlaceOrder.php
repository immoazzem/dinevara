<?php

namespace App\Modules\Ordering\Actions;

use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Menu\Services\MenuService;
use App\Modules\Ordering\Events\OrderPlaced;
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
    ): Order {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'An order needs at least one line.']);
        }

        $existing = Order::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($branch, $lines, $idempotencyKey, $session, $actor, $channel, $type, $guestName, $guestPhone, $fireToKitchen, $customer) {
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

                $order = Order::create([
                    'tenant_id' => $branch->tenant_id,
                    'branch_id' => $branch->id,
                    'table_session_id' => $session?->id,
                    'customer_id' => $customer?->id,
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
                    'placed_at' => now(),
                ]);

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
