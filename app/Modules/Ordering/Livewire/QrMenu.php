<?php

namespace App\Modules\Ordering\Livewire;

use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Menu\Models\Product;
use App\Modules\Menu\Services\MenuService;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Models\ServiceRequest;
use App\Modules\Ordering\QrGuestBinding;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * QR guest ordering (P2B-01): a signed, table-bound link opens the
 * branch menu; the guest builds a cart with modifiers and submits an
 * idempotent order. Prices are always resolved server-side.
 */
#[Layout('layouts.guest')]
class QrMenu extends Component
{
    #[Locked]
    public int $tenantId;

    #[Locked]
    public int $tableId;

    public string $locale = 'bn';

    /** @var array<int, array{product_id: int, qty: int, modifiers: array<int>, note: string}> */
    public array $cart = [];

    /**
     * Idempotency UUID bound to this logical client request. It
     * lives in the component state the browser carries, never in
     * mutable server session storage: if the server commits an
     * order but the response never reaches the browser, the
     * browser still holds this UUID and its retry reuses it, so
     * PlaceOrder returns the original order. The server rotates
     * it only inside a success response the browser receives.
     */
    public string $submissionUuid = '';

    public ?int $selectedProductId = null;

    /** @var array<int> */
    public array $selectedModifiers = [];

    public int $selectedQty = 1;

    public string $selectedNote = '';

    public string $notice = '';

    public function mount(string $tenant, int $table): void
    {
        $tenantModel = Tenant::where('slug', $tenant)->firstOrFail();
        $tableModel = DiningTable::withoutTenantScope()
            ->where('tenant_id', $tenantModel->id)->findOrFail($table);

        $token = (string) request()->query('k', '');
        if ($token !== '' && $tableModel->verifyQrToken($token)) {
            QrGuestBinding::bind($tenantModel, $tableModel);
        } else {
            // No (valid) token in the URL: only an existing binding
            // under the table's current token generation may proceed.
            QrGuestBinding::validate($tenantModel, $tableModel, false);
        }

        $this->tenantId = $tenantModel->id;
        $this->tableId = $tableModel->id;
        $this->locale = session('qr_locale:'.$tenantModel->id, $tenantModel->default_locale ?? 'bn');

        $this->ensureSession();
        // Prepare the client-held submission UUID up front so
        // concurrent first submissions share one logical-order key.
        $this->submissionUuid = (string) Str::uuid();
    }

    private function context(): TenantContext
    {
        $context = app(TenantContext::class);
        $context->set(Tenant::findOrFail($this->tenantId));

        return $context;
    }

    private function table(): DiningTable
    {
        $this->context();

        return DiningTable::with('branch')->findOrFail($this->tableId);
    }

    /**
     * Revalidate guest authorization server-side on every action:
     * the binding must match this table under its current token
     * generation. Returns the bound dining session when one exists.
     */
    private function authorizeGuest(bool $forAction = true): ?TableSession
    {
        $tenant = Tenant::findOrFail($this->tenantId);
        $table = DiningTable::withoutTenantScope()
            ->where('tenant_id', $tenant->id)->findOrFail($this->tableId);

        $this->context();

        return QrGuestBinding::validate($tenant, $table, $forAction);
    }

    private function branch(): Branch
    {
        return $this->table()->branch;
    }

    private function tableSession(): ?TableSession
    {
        // The guest's session is the bound session only. Binding
        // happens at scan time when a session is active, on the
        // first action after a staff/auto-open, and here after an
        // auto-open — never by silently adopting whatever session
        // happens to be active later.
        $bound = QrGuestBinding::get($this->tenantId);
        if (! empty($bound['session_id'])) {
            return TableSession::find((int) $bound['session_id']);
        }

        return null;
    }

    private function ensureSession(): void
    {
        $this->context();
        if ($this->tableSession()) {
            return;
        }

        $autoOpen = (bool) app(TenantSettings::class)->get('qr_auto_open_sessions', false);
        if ($autoOpen) {
            try {
                app(TableSessionActions::class)->open($this->table(), 2, null, 'qr');
            } catch (ValidationException) {
                // A concurrent guest/staff open won the race; the
                // table now has its one active session.
            }
            // Bind the guest to the session that is now available,
            // before their first order.
            $active = $this->table()->activeSession();
            if ($active !== null) {
                QrGuestBinding::bindSession($this->tenantId, $active->id);
            }
        }
    }

    public function setLocale(string $locale): void
    {
        $this->locale = in_array($locale, ['bn', 'en'], true) ? $locale : 'bn';
        session(['qr_locale:'.$this->tenantId => $this->locale]);
    }

    public function selectProduct(int $productId): void
    {
        $this->authorizeGuest();
        $this->selectedProductId = $productId;
        $this->selectedModifiers = [];
        $this->selectedQty = 1;
        $this->selectedNote = '';
        $this->notice = '';
    }

    public function closeProduct(): void
    {
        $this->selectedProductId = null;
    }

    public function addToCart(): void
    {
        $this->authorizeGuest();
        if (! $this->selectedProductId) {
            return;
        }

        try {
            app(MenuService::class)->priceLine($this->branch(), $this->selectedProductId, max(1, $this->selectedQty), $this->selectedModifiers);
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? 'Could not add this item.';

            return;
        }

        $key = md5($this->selectedProductId.':'.implode(',', $this->selectedModifiers).':'.trim($this->selectedNote));
        $this->cart[$key] = [
            'product_id' => $this->selectedProductId,
            'qty' => ($this->cart[$key]['qty'] ?? 0) + max(1, $this->selectedQty),
            'modifiers' => array_values($this->selectedModifiers),
            'note' => trim($this->selectedNote),
        ];
        $this->selectedProductId = null;
        $this->notice = $this->locale === 'en' ? 'Added to your order.' : 'অর্ডারে যোগ হয়েছে।';
    }

    public function removeLine(string $key): void
    {
        $this->authorizeGuest();
        unset($this->cart[$key]);
    }

    public function submitOrder(): void
    {
        $this->authorizeGuest();
        $limiterKey = 'qr-submit:'.$this->tableId.':'.request()->ip();
        if (RateLimiter::tooManyAttempts($limiterKey, 10)) {
            $this->notice = $this->locale === 'en' ? 'Too many attempts. Please wait a minute.' : 'অনেকবার চেষ্টা হয়েছে। এক মিনিট অপেক্ষা করুন।';

            return;
        }
        RateLimiter::hit($limiterKey, 60);

        $this->ensureSession();
        $session = $this->tableSession();
        if (! $session) {
            $this->notice = $this->locale === 'en'
                ? 'Your table is not open yet. Please ask our staff to open it.'
                : 'আপনার টেবিল এখনো খোলা হয়নি। অনুগ্রহ করে কর্মীদের খুলতে বলুন।';

            return;
        }

        if ($this->cart === []) {
            $this->notice = $this->locale === 'en' ? 'Your cart is empty.' : 'আপনার কার্ট খালি।';

            return;
        }

        // One stable UUID per logical client request: retries and
        // concurrent submissions carrying it reuse it and
        // PlaceOrder returns the original order. The UUID comes
        // from the browser's component state, so a retry after a
        // lost response still carries the original UUID.
        if (! Str::isUuid($this->submissionUuid)) {
            $this->submissionUuid = (string) Str::uuid();
        }
        $idempotencyKey = $this->submissionUuid;

        try {
            $customer = Auth::guard('customer')->user();
            $order = app(PlaceOrder::class)->execute(
                $this->branch(),
                array_values($this->cart),
                $idempotencyKey,
                $session,
                null,
                'qr',
                'dine_in',
                null,
                null,
                true,
                $customer instanceof Customer && $customer->tenant_id === $this->tenantId ? $customer : null,
            );
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? 'Order failed.';

            return;
        }

        // Rotate inside this success response only: a browser that
        // receives it starts its next intentional order (even the
        // same dish again) with a fresh UUID, while a browser that
        // never receives it keeps the original UUID and its retry
        // is deduplicated.
        $this->submissionUuid = (string) Str::uuid();
        QrGuestBinding::bindSession($this->tenantId, $session->id);
        $this->cart = [];

        $this->redirectRoute('qr.tracking', [
            'tenant' => Tenant::findOrFail($this->tenantId)->slug,
            'table' => $this->tableId,
            'order' => $order->id,
        ]);
    }

    public function callWaiter(): void
    {
        $this->authorizeGuest();
        $this->ensureSession();
        $session = $this->tableSession();
        if (! $session) {
            $this->notice = $this->locale === 'en' ? 'Please ask our staff to open your table first.' : 'আগে কর্মীদের টেবিল খুলতে বলুন।';

            return;
        }

        ServiceRequest::openFor($session, 'waiter');
        $this->notice = $this->locale === 'en' ? 'Our waiter has been called.' : 'ওয়েটারকে ডাকা হয়েছে।';
    }

    public function requestBill(): void
    {
        $this->authorizeGuest();
        $this->ensureSession();
        $session = $this->tableSession();
        if (! $session) {
            $this->notice = $this->locale === 'en' ? 'Please ask our staff to open your table first.' : 'আগে কর্মীদের টেবিল খুলতে বলুন।';

            return;
        }

        ServiceRequest::openFor($session, 'bill');
        if ($session->status === 'open') {
            app(TableSessionActions::class)->requestBill($session, null);
        }
        $this->notice = $this->locale === 'en' ? 'Bill requested. Please pay at the counter or to our waiter.' : 'বিল চাওয়া হয়েছে। কাউন্টারে বা ওয়েটারকে পেমেন্ট করুন।';
    }

    public function render(): mixed
    {
        $this->authorizeGuest(false);
        $branch = $this->branch();
        $menu = app(MenuService::class)->menuForBranch($branch);
        $session = $this->tableSession();

        $cartLines = [];
        $cartTotal = 0;
        foreach ($this->cart as $key => $line) {
            try {
                $priced = app(MenuService::class)->priceLine($branch, $line['product_id'], $line['qty'], $line['modifiers']);
            } catch (ValidationException) {
                unset($this->cart[$key]);

                continue;
            }
            $cartLines[$key] = ['line' => $line, 'priced' => $priced];
            $cartTotal += $priced['line_total_minor'];
        }

        $selected = $this->selectedProductId
            ? Product::with(['modifierGroups.modifiers', 'category.modifierGroups.modifiers'])->find($this->selectedProductId)
            : null;

        return view('livewire.ordering.qr-menu', [
            'tenant' => Tenant::findOrFail($this->tenantId),
            'table' => $this->table(),
            'branch' => $branch,
            'menu' => $menu,
            'session' => $session,
            'cartLines' => $cartLines,
            'cartTotal' => $cartTotal,
            'selected' => $selected,
            'openRequests' => $session
                ? ServiceRequest::where('table_session_id', $session->id)->whereIn('status', ['open', 'acknowledged'])->get()
                : collect(),
        ]);
    }
}
