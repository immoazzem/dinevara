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
        if ($order->order_status !== 'completed') {
            throw ValidationException::withMessages(['order_id' => 'Reviews open after the order is completed.']);
        }
        // Verified means paid in aggregate across every live
        // invoice covering the order (QA round 4 P1-5): one
        // settled split share never unlocks a review while a
        // sibling invoice is outstanding or items are uncovered,
        // and a fully refunded order is not verified-paid.
        $settlement = $order->settlement();
        $paid = $settlement['invoices'] > 0
            && $settlement['balance_minor'] === 0
            && $settlement['uncovered_minor'] === 0
            && ($settlement['net_paid_minor'] > 0 || $settlement['status'] === 'paid');
        if (! $paid) {
            throw ValidationException::withMessages(['order_id' => 'Reviews open after the order is paid.']);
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
