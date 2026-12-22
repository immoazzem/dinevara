<?php

namespace App\Modules\Ordering\Livewire;

use App\Modules\Ordering\Models\Order;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Public tracking for an online order (P2C-02): reachable only
 * with the order's unguessable tracking token. Shows the
 * fulfilment timeline and the invoice balance.
 */
#[Layout('layouts.guest')]
class OnlineTracking extends Component
{
    public string $locale = 'bn';

    public Order $order;

    public function mount(string $tenant, string $token): void
    {
        $tenantModel = Tenant::where('slug', $tenant)->firstOrFail();
        app(TenantContext::class)->set($tenantModel);
        $this->locale = session('customer_locale:'.$tenantModel->id, $tenantModel->default_locale ?? 'bn');

        $this->order = Order::query()
            ->where('tracking_token', $token)
            ->where('channel', 'online')
            ->with(['items.modifiers', 'invoices.lines', 'deliveryZone', 'branch'])
            ->firstOrFail();
    }

    public function setLocale(string $locale): void
    {
        $this->locale = in_array($locale, ['bn', 'en'], true) ? $locale : 'bn';
    }

    public function render()
    {
        $this->order->refresh()->load(['items.modifiers', 'invoices.lines', 'deliveryZone', 'branch']);

        return view('livewire.ordering.online-tracking', [
            'tenant' => Tenant::findOrFail($this->order->tenant_id),
        ]);
    }
}
