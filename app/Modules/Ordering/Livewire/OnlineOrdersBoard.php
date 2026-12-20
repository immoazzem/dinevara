<?php

namespace App\Modules\Ordering\Livewire;

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\RolePermissions;
use App\Modules\Ordering\Models\Order;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Staff board for online pickup/delivery orders (P2C-02):
 * collect cash payment against the auto-issued invoice and mark
 * orders picked up / delivered. Kitchen progress flows through
 * the KDS as usual.
 */
#[Layout('layouts.staff-wide')]
class OnlineOrdersBoard extends Component
{
    public string $notice = '';

    private function authorizeBoard(): Branch
    {
        $context = app(TenantContext::class);
        $membership = $context->membership();
        if (! RolePermissions::allows($membership, 'floor.session')) {
            abort(403);
        }

        return $context->branch() ?? Branch::query()->where('slug', 'main')->firstOrFail();
    }

    public function collectCash(int $orderId): void
    {
        $branch = $this->authorizeBoard();
        // Taking money needs the billing.charge ability, not just
        // floor access (Phase 2C corrective pass).
        if (! RolePermissions::allows(app(TenantContext::class)->membership(), 'billing.charge')) {
            abort(403);
        }
        $order = Order::query()->where('branch_id', $branch->id)->where('channel', 'online')->findOrFail($orderId);
        $invoice = $order->invoices()->where('status', 'issued')->first();
        if ($invoice === null || $invoice->balance_minor_cache < 1) {
            $this->notice = 'Nothing to collect on this order.';

            return;
        }

        app(BillingActions::class)->recordPayment(
            $branch,
            'cash',
            $invoice->balance_minor_cache,
            [$invoice->id => $invoice->balance_minor_cache],
            'online-cash:'.$order->id.':'.Str::uuid(),
            app(TenantContext::class)->membership(),
            $invoice->balance_minor_cache,
        );
        $this->notice = 'Cash collected for order #'.$order->id.'.';
    }

    public function complete(int $orderId): void
    {
        $branch = $this->authorizeBoard();
        $order = Order::query()->where('branch_id', $branch->id)->where('channel', 'online')->findOrFail($orderId);

        if ($order->order_status === 'completed') {
            $this->notice = 'Order #'.$order->id.' is already completed.';

            return;
        }
        if ($order->order_status === 'cancelled') {
            $this->notice = 'Order #'.$order->id.' was cancelled and cannot be completed.';

            return;
        }

        // Handover requires the kitchen to have finished every
        // live item and the bill to be settled (cash on
        // delivery/pickup is collected first).
        $unserved = $order->items()->whereNull('voided_at')->where('fulfilment_status', '!=', 'served')->count();
        if ($unserved > 0) {
            $this->notice = 'Order #'.$order->id.' still has items in the kitchen.';

            return;
        }
        $invoice = $order->invoices()->where('status', '!=', 'voided')->first();
        if ($invoice === null || $invoice->balance_minor_cache > 0) {
            $this->notice = 'Collect payment for order #'.$order->id.' before completing it.';

            return;
        }

        $order->forceFill([
            'order_status' => 'completed',
            'fulfilment_status' => 'completed',
            'version' => $order->version + 1,
        ])->save();
        $order->recordEvent('completed', 'membership:'.app(TenantContext::class)->membership()?->id, [
            'handover' => $order->type === 'delivery' ? 'delivered' : 'picked_up',
        ]);
        $this->notice = 'Order #'.$order->id.' marked '.($order->type === 'delivery' ? 'delivered' : 'picked up').'.';
    }

    public function render()
    {
        $branch = $this->authorizeBoard();

        return view('livewire.ordering.online-orders-board', [
            'branch' => $branch,
            'orders' => Order::query()
                ->where('branch_id', $branch->id)
                ->where('channel', 'online')
                ->whereDate('business_date', BusinessDate::forBranch($branch))
                ->with(['items', 'invoices', 'deliveryZone', 'customer'])
                ->latest('placed_at')
                ->get(),
        ]);
    }
}
