<?php

namespace App\Modules\Ordering\Livewire;

use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Menu\Models\Product;
use App\Modules\Menu\Services\MenuService;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Models\ServiceRequest;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * QR guest ordering (P2B-01): a signed, table-bound link opens the
 * branch menu; the guest builds a cart with modifiers and submits an
 * idempotent order. Prices are always resolved server-side.
 */
#[Layout('layouts.guest')]
class QrMenu extends Component
{
    public int $tenantId;

    public int $tableId;

    public string $locale = 'bn';

    /** @var array<int, array{product_id: int, qty: int, modifiers: array<int>, note: string}> */
    public array $cart = [];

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
        $sessionKey = 'qr_table:'.$tenantModel->id;
        if ($token !== '' && $tableModel->verifyQrToken($token)) {
            session([$sessionKey => $tableModel->id]);
        } elseif ((int) session($sessionKey) !== $tableModel->id) {
            abort(403, 'Invalid table link. Please scan the QR code on your table.');
        }

        $this->tenantId = $tenantModel->id;
        $this->tableId = $tableModel->id;
        $this->locale = session('qr_locale:'.$tenantModel->id, $tenantModel->default_locale ?? 'bn');

        $this->ensureSession();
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

    private function branch(): Branch
    {
        return $this->table()->branch;
    }

    private function tableSession(): ?TableSession
    {
        return $this->table()->activeSession();
    }

    private function ensureSession(): void
    {
        $this->context();
        if ($this->tableSession()) {
            return;
        }

        $autoOpen = (bool) app(TenantSettings::class)->get('qr_auto_open_sessions', false);
        if ($autoOpen) {
            app(TableSessionActions::class)->open($this->table(), 2, null, 'qr');
        }
    }

    public function setLocale(string $locale): void
    {
        $this->locale = in_array($locale, ['bn', 'en'], true) ? $locale : 'bn';
        session(['qr_locale:'.$this->tenantId => $this->locale]);
    }

    public function selectProduct(int $productId): void
    {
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
        unset($this->cart[$key]);
    }

    public function submitOrder(): void
    {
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

        $idempotencyKey = session('qr_idem:'.$this->tableId) ?? (string) Str::uuid();
        session(['qr_idem:'.$this->tableId => $idempotencyKey]);

        try {
            $order = app(PlaceOrder::class)->execute(
                $this->branch(),
                array_values($this->cart),
                $idempotencyKey,
                $session,
                null,
                'qr',
                'dine_in',
            );
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? 'Order failed.';

            return;
        }

        session(['qr_idem:'.$this->tableId => (string) Str::uuid()]);
        $this->cart = [];

        $this->redirectRoute('qr.tracking', [
            'tenant' => Tenant::findOrFail($this->tenantId)->slug,
            'table' => $this->tableId,
            'order' => $order->id,
        ]);
    }

    public function callWaiter(): void
    {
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
