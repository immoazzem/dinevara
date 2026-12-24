<?php

namespace App\Modules\Ordering\Livewire;

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\RolePermissions;
use App\Modules\Ordering\Models\Order;
use App\Modules\Tenancy\TenantContext;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\DB;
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

        // Balance-based selection across EVERY live invoice
        // (QA round 5 P1-1): status='issued' missed a
        // partially_refunded bill with money still outstanding,
        // and first-invoice selection missed unpaid siblings.
        // Lock invoices (ID order) then the order — the same
        // hierarchy recordPayment uses — so two collectors
        // serialize and the second sees the settled balance.
        $collected = DB::transaction(function () use ($branch, $order) {
            $invoiceIds = $order->liveInvoices()->pluck('id')->all();
            $invoices = Invoice::query()->whereIn('id', $invoiceIds)->orderBy('id')->lockForUpdate()->get();
            Order::query()->lockForUpdate()->findOrFail($order->id);

            $outstanding = $invoices->filter(fn (Invoice $invoice) => $invoice->balance_minor_cache > 0);
            if ($outstanding->isEmpty()) {
                return 0;
            }
            $allocations = $outstanding->mapWithKeys(fn (Invoice $invoice) => [$invoice->id => $invoice->balance_minor_cache])->all();
            $total = (int) array_sum($allocations);
            app(BillingActions::class)->recordPayment(
                $branch,
                'cash',
                $total,
                $allocations,
                'online-cash:'.$order->id.':'.Str::uuid(),
                app(TenantContext::class)->membership(),
                $total,
            );

            return $total;
        });

        $this->notice = $collected > 0
            ? 'Cash collected for order #'.$order->id.'.'
            : 'Nothing to collect on this order.';
    }

    public function complete(int $orderId): void
    {
        $branch = $this->authorizeBoard();
        $order = Order::query()->where('branch_id', $branch->id)->where('channel', 'online')->findOrFail($orderId);

        // Handover aggregates every live invoice plus residual
        // coverage under lock (QA round 5 P1-1): checking only
        // the first non-voided invoice let a paid first invoice
        // hide an unpaid sibling. Lock invoices (ID order),
        // then order, then items — consistent with payment and
        // kitchen hierarchies.
        $this->notice = DB::transaction(function () use ($order) {
            $invoiceIds = $order->liveInvoices()->pluck('id')->all();
            Invoice::query()->whereIn('id', $invoiceIds)->orderBy('id')->lockForUpdate()->get();
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $items = $locked->items()->orderBy('id')->lockForUpdate()->get();

            if ($locked->order_status === 'completed') {
                return 'Order #'.$locked->id.' is already completed.';
            }
            if ($locked->order_status === 'cancelled') {
                return 'Order #'.$locked->id.' was cancelled and cannot be completed.';
            }
            $unserved = $items->filter(fn ($item) => $item->voided_at === null && $item->fulfilment_status !== 'served')->count();
            if ($unserved > 0) {
                return 'Order #'.$locked->id.' still has items in the kitchen.';
            }
            $settlement = $locked->settlement();
            if ($settlement['balance_minor'] > 0 || $settlement['uncovered_minor'] > 0) {
                return 'Collect payment for order #'.$locked->id.' before completing it.';
            }

            $locked->forceFill([
                'order_status' => 'completed',
                'fulfilment_status' => 'completed',
                'version' => $locked->version + 1,
            ])->save();
            $locked->recordEvent('completed', 'membership:'.app(TenantContext::class)->membership()?->id, [
                'handover' => $locked->type === 'delivery' ? 'delivered' : 'picked_up',
            ]);

            return 'Order #'.$locked->id.' marked '.($locked->type === 'delivery' ? 'delivered' : 'picked up').'.';
        });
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
