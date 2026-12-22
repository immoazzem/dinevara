<?php

namespace App\Modules\Ordering\Livewire;

use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\ServiceRequest;
use App\Modules\Ordering\QrGuestBinding;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Live guest order tracking (P2B-01): shows the bound dining
 * session's orders and per-item kitchen progress. Guest
 * authorization is bound to that specific session and the table's
 * current QR token generation, and is revalidated on every request
 * and action (Phase 2B corrective pass). Polls every few seconds;
 * realtime updates layer on top when Reverb is connected (P2B-03).
 */
#[Layout('layouts.guest')]
class QrTracking extends Component
{
    #[Locked]
    public int $tenantId;

    #[Locked]
    public int $tableId;

    #[Locked]
    public int $orderId;

    #[Locked]
    public int $sessionId;

    public string $locale = 'bn';

    public string $notice = '';

    public function mount(string $tenant, int $table, int $order): void
    {
        $tenantModel = Tenant::where('slug', $tenant)->firstOrFail();
        $tableModel = DiningTable::withoutTenantScope()
            ->where('tenant_id', $tenantModel->id)->findOrFail($table);

        $token = (string) request()->query('k', '');
        if ($token !== '' && $tableModel->verifyQrToken($token)) {
            QrGuestBinding::bind($tenantModel, $tableModel);
        }

        app(TenantContext::class)->set($tenantModel);

        // Binding first: rotation, transfer and merge revoke with
        // 403 before any order data is touched.
        $bound = QrGuestBinding::validate($tenantModel, $tableModel, false);

        $orderModel = Order::with('tableSession')->findOrFail($order);
        abort_unless($orderModel->tableSession && $orderModel->tableSession->table_id === $tableModel->id, 404);
        if ($bound === null) {
            // First tracking access after ordering (or a fresh scan):
            // bind to this order's session only while it is live.
            abort_unless($orderModel->tableSession->isActive(), 403, 'Your table session has ended. Please scan the QR code on your table.');
            QrGuestBinding::bindSession($tenantModel->id, $orderModel->tableSession->id);
            $bound = $orderModel->tableSession;
        }
        abort_unless($bound->id === $orderModel->tableSession->id, 403, 'This order belongs to a different table session.');

        $this->tenantId = $tenantModel->id;
        $this->tableId = $tableModel->id;
        $this->orderId = $orderModel->id;
        $this->sessionId = $bound->id;
        $this->locale = session('qr_locale:'.$tenantModel->id, $tenantModel->default_locale ?? 'bn');
    }

    /**
     * Revalidate guest authorization server-side and return the
     * bound dining session. Client-supplied identifiers are never
     * trusted: tenant, table and session all come from the binding.
     */
    private function authorizeGuest(bool $forAction): TableSession
    {
        $tenant = Tenant::findOrFail($this->tenantId);
        $table = DiningTable::withoutTenantScope()
            ->where('tenant_id', $tenant->id)->findOrFail($this->tableId);

        app(TenantContext::class)->set($tenant);

        $session = QrGuestBinding::validate($tenant, $table, $forAction);
        abort_unless($session !== null && $session->id === $this->sessionId, 403, 'Your table session has ended. Please scan the QR code on your table.');

        return $session;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = in_array($locale, ['bn', 'en'], true) ? $locale : 'bn';
        session(['qr_locale:'.$this->tenantId => $this->locale]);
    }

    public function callWaiter(): void
    {
        $session = $this->authorizeGuest(true);
        ServiceRequest::openFor($session, 'waiter');
        $this->notice = $this->locale === 'en' ? 'Our waiter has been called.' : 'ওয়েটারকে ডাকা হয়েছে।';
    }

    public function requestBill(): void
    {
        $session = $this->authorizeGuest(true);
        ServiceRequest::openFor($session, 'bill');
        if ($session->status === 'open') {
            app(TableSessionActions::class)->requestBill($session, null);
        }
        $this->notice = $this->locale === 'en' ? 'Bill requested.' : 'বিল চাওয়া হয়েছে।';
    }

    public function render(): mixed
    {
        $session = $this->authorizeGuest(false);
        $order = Order::with(['items.modifiers', 'tableSession.table', 'tableSession.orders.items'])
            ->where('table_session_id', $session->id)
            ->findOrFail($this->orderId);

        return view('livewire.ordering.qr-tracking', [
            'tenant' => Tenant::findOrFail($this->tenantId),
            'order' => $order,
            'session' => $session,
            'sessionOrders' => $session->orders->sortByDesc('id')->values(),
            'openRequests' => ServiceRequest::where('table_session_id', $session->id)
                ->whereIn('status', ['open', 'acknowledged'])->get(),
            'sessionActive' => $session->isActive(),
        ]);
    }
}
