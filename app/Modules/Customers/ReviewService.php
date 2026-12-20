<?php

namespace App\Modules\Customers;

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\Review;
use App\Modules\Ordering\Models\Order;
use Illuminate\Validation\ValidationException;

/**
 * Verified customer reviews (P2C-04): only the customer who
 * placed a completed order may review it, once per order.
 * Staff moderate visibility from the back office.
 */
class ReviewService
{
    public function review(Customer $customer, Order $order, int $rating, ?string $body = null): Review
    {
        if ($order->customer_id !== $customer->id) {
            throw ValidationException::withMessages(['order_id' => 'You can only review your own orders.']);
        }
        if ($order->order_status !== 'completed' && $order->fulfilment_status !== 'completed') {
            throw ValidationException::withMessages(['order_id' => 'Reviews open after the order is completed.']);
        }
        if ($rating < 1 || $rating > 5) {
            throw ValidationException::withMessages(['rating' => 'Rating must be between 1 and 5.']);
        }
        if (Review::query()->where('order_id', $order->id)->exists()) {
            throw ValidationException::withMessages(['order_id' => 'This order already has a review.']);
        }

        return Review::create([
            'tenant_id' => $order->tenant_id,
            'branch_id' => $order->branch_id,
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'rating' => $rating,
            'body' => $body !== null && trim($body) !== '' ? trim($body) : null,
            'is_visible' => true,
        ]);
    }
}
