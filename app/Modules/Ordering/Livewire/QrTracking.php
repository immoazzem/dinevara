<?php

namespace App\Modules\Ordering\Livewire;

use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\ServiceRequest;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Live guest order tracking (P2B-01): shows the session's orders and
 * per-item kitchen progress. Polls every few seconds; realtime
 * updates layer on top when Reverb is connected (P2B-03).
 */
#[Layout('layouts.guest')]
class QrTracking extends Component
{
    public int $tenantId;

    public int $tableId;

    public int $orderId;

    public string $locale = 'bn';

    public string $notice = '';

    public function mount(string $tenant, int $table, int $order): void
    {
        $tenantModel = Tenant::where('slug', $tenant)->firstOrFail();
        $tableModel = DiningTable::withoutTenantScope()
            ->where('tenant_id', $tenantModel->id)->findOrFail($table);

        $token = (string) request()->query('k', '');
        $sessionKey = 'qr_table:'.$tenantModel->id;
        if ($token !== '' && $tableModel->verifyQrToken($token)) {
            session([$sessionKey => $tableModel->id]);
        } elseif ((int) session($sessionKey) !== $tableModel->id) {
            abort(403, 'Invalid table link. Please scan the QR code on your table.');
        }

        app(TenantContext::class)->set($tenantModel);
        $orderModel = Order::with('tableSession')->findOrFail($order);
        abort_unless($orderModel->tableSession && $orderModel->tableSession->table_id === $tableModel->id, 404);

        $this->tenantId = $tenantModel->id;
        $this->tableId = $tableModel->id;
        $this->orderId = $orderModel->id;
        $this->locale = session('qr_locale:'.$tenantModel->id, $tenantModel->default_locale ?? 'bn');
    }

    public function setLocale(string $locale): void
    {
        $this->locale = in_array($locale, ['bn', 'en'], true) ? $locale : 'bn';
        session(['qr_locale:'.$this->tenantId => $this->locale]);
    }

    public function callWaiter(): void
    {
        app(TenantContext::class)->set(Tenant::findOrFail($this->tenantId));
        $order = Order::with('tableSession')->findOrFail($this->orderId);
        if ($order->tableSession) {
            ServiceRequest::openFor($order->tableSession, 'waiter');
            $this->notice = $this->locale === 'en' ? 'Our waiter has been called.' : 'ওয়েটারকে ডাকা হয়েছে।';
        }
    }

    public function requestBill(): void
    {
        app(TenantContext::class)->set(Tenant::findOrFail($this->tenantId));
        $order = Order::with('tableSession')->findOrFail($this->orderId);
        if ($order->tableSession) {
            ServiceRequest::openFor($order->tableSession, 'bill');
            if ($order->tableSession->status === 'open') {
                app(TableSessionActions::class)->requestBill($order->tableSession, null);
            }
            $this->notice = $this->locale === 'en' ? 'Bill requested.' : 'বিল চাওয়া হয়েছে।';
        }
    }

    public function render(): mixed
    {
        app(TenantContext::class)->set(Tenant::findOrFail($this->tenantId));
        $order = Order::with(['items.modifiers', 'tableSession.table', 'tableSession.orders.items'])->findOrFail($this->orderId);
        $session = $order->tableSession;

        return view('livewire.ordering.qr-tracking', [
            'tenant' => Tenant::findOrFail($this->tenantId),
            'order' => $order,
            'session' => $session,
            'sessionOrders' => $session ? $session->orders->sortByDesc('id')->values() : collect([$order]),
            'openRequests' => $session
                ? ServiceRequest::where('table_session_id', $session->id)->whereIn('status', ['open', 'acknowledged'])->get()
                : collect(),
        ]);
    }
}
