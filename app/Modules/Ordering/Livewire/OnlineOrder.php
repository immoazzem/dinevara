<?php

namespace App\Modules\Ordering\Livewire;

use App\Modules\Customers\LoyaltyService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Menu\Services\MenuService;
use App\Modules\Ordering\Actions\OnlineCheckout;
use App\Modules\Ordering\Models\DeliveryZone;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Support\BdPhone;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Online pickup/delivery ordering (P2C-02): branch menu, cart
 * (shared with account reorder), zone fees and minimums enforced
 * server-side by PlaceOrder, invoice auto-issued at placement,
 * client-bound submission UUID so a lost response cannot
 * duplicate the order.
 */
#[Layout('layouts.guest')]
class OnlineOrder extends Component
{
    #[Locked]
    public int $tenantId;

    public string $locale = 'bn';

    public ?int $branchId = null;

    /** @var array<int, array{product_id:int, qty:int, modifiers:array<int,int>, note:string}> */
    public array $cart = [];

    public ?int $selectedProductId = null;

    public int $selectedQty = 1;

    /** @var array<int, int> */
    public array $selectedModifiers = [];

    public string $fulfilment = 'pickup'; // pickup | delivery

    public ?int $zoneId = null;

    public ?int $addressId = null;

    public string $addressText = '';

    public string $guestName = '';

    public string $guestPhone = '';

    public string $notes = '';

    public string $notice = '';

    public bool $redeemPoints = false;

    /** Client-bound submission UUID: rotated only in the success response. */
    public string $submissionUuid = '';

    public function mount(string $tenant): void
    {
        $tenantModel = Tenant::where('slug', $tenant)->firstOrFail();
        app(TenantContext::class)->set($tenantModel);
        $this->tenantId = $tenantModel->id;
        $this->locale = session('customer_locale:'.$tenantModel->id, $tenantModel->default_locale ?? 'bn');
        $this->branchId = $tenantModel->branches()->orderBy('id')->value('id');
        $this->cart = session('online_cart:'.$tenantModel->id, []);
        $this->submissionUuid = (string) Str::uuid();

        $customer = $this->customer();
        if ($customer !== null) {
            $this->guestName = $customer->name;
            $this->guestPhone = $customer->phone;
            $this->addressId = $customer->defaultAddress()?->id;
        }
    }

    private function tenant(): Tenant
    {
        return Tenant::findOrFail($this->tenantId);
    }

    private function branch(): Branch
    {
        app(TenantContext::class)->set($this->tenant());

        return Branch::findOrFail($this->branchId);
    }

    private function customer(): ?Customer
    {
        app(TenantContext::class)->set($this->tenant());
        $customer = Auth::guard('customer')->user();

        return $customer instanceof Customer && $customer->tenant_id === $this->tenantId ? $customer : null;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = in_array($locale, ['bn', 'en'], true) ? $locale : 'bn';
        session(['customer_locale:'.$this->tenantId => $this->locale]);
    }

    public function setBranch(int $branchId): void
    {
        app(TenantContext::class)->set($this->tenant());
        $this->branchId = Branch::findOrFail($branchId)->id;
        $this->zoneId = null;
        $this->pruneUnavailableLines();
    }

    /**
     * Drop cart lines the current branch cannot price (product
     * deactivated, not sold here, modifier gone) instead of
     * failing the whole page; the customer is told what changed.
     */
    private function pruneUnavailableLines(): void
    {
        $branch = $this->branch();
        $kept = [];
        $dropped = 0;
        foreach ($this->cart as $line) {
            try {
                app(MenuService::class)->priceLine($branch, (int) $line['product_id'], (int) $line['qty'], $line['modifiers']);
                $kept[] = $line;
            } catch (ValidationException) {
                $dropped++;
            }
        }
        if ($dropped > 0) {
            $this->cart = $kept;
            $this->persistCart();
            $this->notice = $this->locale === 'en'
                ? 'Some items are no longer available at this branch and were removed from your cart.'
                : 'কিছু আইটেম এই ব্রাঞ্চে আর পাওয়া যাচ্ছে না, কার্ট থেকে সরিয়ে দেওয়া হয়েছে।';
        }
    }

    public function selectProduct(int $productId): void
    {
        $this->selectedProductId = $productId;
        $this->selectedQty = 1;
        $this->selectedModifiers = [];
    }

    public function addToCart(): void
    {
        if ($this->selectedProductId === null) {
            return;
        }
        // Validate pricing server-side before accepting the line.
        app(MenuService::class)->priceLine($this->branch(), $this->selectedProductId, min(100, max(1, $this->selectedQty)), $this->selectedModifiers);

        $this->cart[] = [
            'product_id' => $this->selectedProductId,
            'qty' => min(100, max(1, $this->selectedQty)),
            'modifiers' => array_values(array_map('intval', $this->selectedModifiers)),
            'note' => '',
        ];
        $this->selectedProductId = null;
        $this->persistCart();
    }

    public function removeLine(int $index): void
    {
        unset($this->cart[$index]);
        $this->cart = array_values($this->cart);
        $this->persistCart();
    }

    private function persistCart(): void
    {
        session(['online_cart:'.$this->tenantId => $this->cart]);
    }

    public function placeOrder(): void
    {
        $branch = $this->branch();
        if ($this->cart === []) {
            $this->notice = $this->locale === 'en' ? 'Your cart is empty.' : 'আপনার কার্ট খালি।';

            return;
        }

        $customer = $this->customer();
        $name = $customer !== null ? $customer->name : trim($this->guestName);
        $phone = BdPhone::normalize($customer !== null ? $customer->phone : $this->guestPhone);
        if ($name === '' || $phone === null) {
            $this->notice = $this->locale === 'en'
                ? 'Please give your name and a valid mobile number.'
                : 'আপনার নাম ও সঠিক মোবাইল নম্বর দিন।';

            return;
        }

        $zone = null;
        $address = null;
        if ($this->fulfilment === 'delivery') {
            $zone = DeliveryZone::query()->where('branch_id', $branch->id)->find($this->zoneId);
            if ($customer !== null && $this->addressId !== null) {
                $saved = $customer->addresses()->find($this->addressId);
                $address = $saved !== null ? $saved->address.($saved->zone ? ', '.$saved->zone : '') : null;
            }
            $address = $address ?? (trim($this->addressText) !== '' ? trim($this->addressText) : null);
        }

        if (! Str::isUuid($this->submissionUuid)) {
            $this->submissionUuid = (string) Str::uuid();
        }

        // Public endpoint abuse guard: bound submissions per
        // phone + IP. Duplicate submissions of the same logical
        // order stay safe through the submission UUID.
        $limiterKey = 'online-order:'.$this->tenantId.':'.$phone.':'.request()->ip();
        if (RateLimiter::tooManyAttempts($limiterKey, 10)) {
            $this->notice = $this->locale === 'en'
                ? 'Too many order attempts. Please wait a minute.'
                : 'অনেকবার অর্ডারের চেষ্টা হয়েছে। এক মিনিট অপেক্ষা করুন।';

            return;
        }
        RateLimiter::hit($limiterKey, 60);

        // Request the full balance; billing spends only the blocks
        // this bill can absorb and preserves the rest.
        $points = 0;
        if ($this->redeemPoints && $customer !== null) {
            $points = app(LoyaltyService::class)->balance($customer);
        }

        try {
            // Order, kitchen tickets, invoice and loyalty
            // redemption commit or roll back together.
            $order = app(OnlineCheckout::class)->execute(
                $branch,
                array_values($this->cart),
                $this->submissionUuid,
                $this->fulfilment === 'delivery' ? 'delivery' : 'takeaway',
                $name,
                $phone,
                $customer,
                $zone,
                $address,
                $this->notes,
                $points,
            );
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? '';

            return;
        }

        $this->cart = [];
        $this->persistCart();
        $this->submissionUuid = (string) Str::uuid();

        $this->redirectRoute('public.order-tracking', [
            'tenant' => $this->tenant()->slug,
            'token' => $order->tracking_token,
        ]);
    }

    public function render()
    {
        $branch = $this->branch();
        $menu = app(MenuService::class)->menuForBranch($branch);
        $priced = [];
        $subtotal = 0;
        foreach ($this->cart as $i => $line) {
            try {
                $p = app(MenuService::class)->priceLine($branch, $line['product_id'], $line['qty'], $line['modifiers']);
            } catch (ValidationException) {
                // Stale line (deactivated or branch-mismatched):
                // prune it instead of failing the page.
                unset($this->cart[$i]);
                $this->notice = $this->locale === 'en'
                    ? 'Some items are no longer available and were removed from your cart.'
                    : 'কিছু আইটেম আর পাওয়া যাচ্ছে না, কার্ট থেকে সরিয়ে দেওয়া হয়েছে।';

                continue;
            }
            $priced[$i] = $p;
            $subtotal += $p['line_total_minor'];
        }
        $this->cart = array_values($this->cart);
        $priced = array_values($priced);

        $zones = DeliveryZone::query()->where('branch_id', $branch->id)->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->get();
        $zone = $zones->firstWhere('id', $this->zoneId);

        return view('livewire.ordering.online-order', [
            'tenant' => $this->tenant(),
            'branches' => $this->tenant()->branches()->orderBy('id')->get(),
            'branch' => $branch,
            'menu' => $menu,
            'priced' => $priced,
            'subtotal' => $subtotal,
            'zones' => $zones,
            'zone' => $zone,
            'customer' => $this->customer(),
            'loyaltyBalance' => $this->customer() !== null ? app(LoyaltyService::class)->balance($this->customer()) : 0,
        ]);
    }
}
