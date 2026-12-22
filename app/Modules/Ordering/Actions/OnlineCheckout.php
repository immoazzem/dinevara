<?php

namespace App\Modules\Ordering\Actions;

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Ordering\Models\DeliveryZone;
use App\Modules\Ordering\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Atomic online checkout (Phase 2C corrective pass): order
 * creation, kitchen tickets, invoice issuance and loyalty
 * redemption commit or roll back together, so a failed invoice
 * can never leave an orphaned order and a duplicate submission
 * returns the original order with its original invoice.
 */
class OnlineCheckout
{
    public function __construct(
        private readonly PlaceOrder $placeOrder,
        private readonly BillingActions $billing,
    ) {}

    /**
     * @param  array<int, array{product_id: int, qty: int, modifiers?: array<int>, note?: string|null}>  $lines
     */
    public function execute(
        Branch $branch,
        array $lines,
        string $submissionUuid,
        string $type,
        string $guestName,
        string $guestPhone,
        ?Customer $customer,
        ?DeliveryZone $deliveryZone,
        ?string $deliveryAddress,
        ?string $notes,
        int $requestedLoyaltyPoints,
    ): Order {
        return DB::transaction(function () use ($branch, $lines, $submissionUuid, $type, $guestName, $guestPhone, $customer, $deliveryZone, $deliveryAddress, $notes, $requestedLoyaltyPoints) {
            $order = $this->placeOrder->execute(
                $branch,
                $lines,
                $submissionUuid,
                null,
                null,
                'online',
                $type,
                $guestName,
                $guestPhone,
                true,
                $customer,
                $deliveryZone,
                $deliveryAddress,
                $notes,
            );

            // Serialize concurrent duplicate submissions on the
            // order row: exactly one of them issues the invoice.
            Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($order->invoices()->where('status', '!=', 'voided')->doesntExist()) {
                $this->billing->issueForOrder($order, null, null, $guestName, $requestedLoyaltyPoints);
            }

            return $order->fresh(['items', 'invoices']);
        });
    }
}
