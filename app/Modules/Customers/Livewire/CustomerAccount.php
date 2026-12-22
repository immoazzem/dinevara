<?php

namespace App\Modules\Customers\Livewire;

use App\Modules\Customers\LoyaltyService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\LoyaltyTransaction;
use App\Modules\Customers\Models\Review;
use App\Modules\Customers\ReviewService;
use App\Modules\Floor\Actions\ReservationActions;
use App\Modules\Floor\Models\Reservation;
use App\Modules\Ordering\Models\Order;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Customer account (P2C-01): profile, saved addresses, order
 * history and reorder. Every query is scoped to the signed-in
 * customer of this tenant — other customers' data is unreachable.
 */
#[Layout('layouts.guest')]
class CustomerAccount extends Component
{
    #[Locked]
    public int $tenantId;

    public string $locale = 'bn';

    public string $tab = 'orders'; // orders | addresses | profile

    public string $notice = '';

    public string $name = '';

    public string $email = '';

    public string $newPassword = '';

    public string $addressLabel = 'Home';

    public string $addressText = '';

    public string $addressZone = '';

    public ?int $editingAddressId = null;

    public ?int $reviewOrderId = null;

    public int $reviewRating = 5;

    public string $reviewBody = '';

    public function mount(string $tenant): void
    {
        $tenantModel = Tenant::where('slug', $tenant)->firstOrFail();
        app(TenantContext::class)->set($tenantModel);
        $this->tenantId = $tenantModel->id;
        $this->locale = session('customer_locale:'.$tenantModel->id, $tenantModel->default_locale ?? 'bn');

        $customer = $this->customer();
        if ($customer === null) {
            $this->redirectRoute('public.login', ['tenant' => $tenantModel->slug]);

            return;
        }
        $this->name = $customer->name;
        $this->email = (string) $customer->email;
    }

    private function tenant(): Tenant
    {
        return Tenant::findOrFail($this->tenantId);
    }

    private function customer(): ?Customer
    {
        app(TenantContext::class)->set($this->tenant());
        $customer = Auth::guard('customer')->user();

        return $customer instanceof Customer && $customer->tenant_id === $this->tenantId ? $customer : null;
    }

    private function requireCustomer(): Customer
    {
        $customer = $this->customer();
        if ($customer === null) {
            abort(403);
        }

        return $customer;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = in_array($locale, ['bn', 'en'], true) ? $locale : 'bn';
        session(['customer_locale:'.$this->tenantId => $this->locale]);
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['orders', 'reservations', 'loyalty', 'addresses', 'profile'], true) ? $tab : 'orders';
        $this->notice = '';
    }

    public function cancelReservation(int $reservationId): void
    {
        $customer = $this->requireCustomer();
        $reservation = Reservation::query()
            ->where('customer_id', $customer->id)
            ->findOrFail($reservationId);
        try {
            app(ReservationActions::class)->cancel($reservation);
            $this->notice = $this->locale === 'en' ? 'Reservation cancelled.' : 'রিজার্ভেশন বাতিল হয়েছে।';
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? '';
        }
    }

    public function saveProfile(): void
    {
        $customer = $this->requireCustomer();
        if (trim($this->name) === '') {
            $this->notice = $this->locale === 'en' ? 'Name cannot be empty.' : 'নাম খালি রাখা যাবে না।';

            return;
        }
        $customer->forceFill([
            'name' => trim($this->name),
            'email' => trim($this->email) !== '' ? trim($this->email) : null,
        ])->save();

        if ($this->newPassword !== '') {
            if (mb_strlen($this->newPassword) < 8) {
                $this->notice = $this->locale === 'en' ? 'Password needs at least 8 characters.' : 'পাসওয়ার্ড কমপক্ষে ৮ অক্ষরের হতে হবে।';

                return;
            }
            $customer->forceFill(['password' => $this->newPassword])->save();
            $this->newPassword = '';
        }

        $this->notice = $this->locale === 'en' ? 'Saved.' : 'সংরক্ষিত হয়েছে।';
    }

    public function saveAddress(): void
    {
        $customer = $this->requireCustomer();
        if (trim($this->addressText) === '') {
            $this->notice = $this->locale === 'en' ? 'Please write the address.' : 'ঠিকানাটি লিখুন।';

            return;
        }

        $data = [
            'label' => trim($this->addressLabel) !== '' ? trim($this->addressLabel) : 'Home',
            'address' => trim($this->addressText),
            'zone' => trim($this->addressZone) !== '' ? trim($this->addressZone) : null,
        ];

        if ($this->editingAddressId !== null) {
            $address = $customer->addresses()->findOrFail($this->editingAddressId);
            $address->forceFill($data)->save();
        } else {
            $address = $customer->addresses()->create($data + [
                'tenant_id' => $this->tenantId,
                'is_default' => ! $customer->addresses()->exists(),
            ]);
        }

        $this->editingAddressId = null;
        $this->addressText = '';
        $this->addressZone = '';
        $this->notice = $this->locale === 'en' ? 'Address saved.' : 'ঠিকানা সংরক্ষিত হয়েছে।';
    }

    public function editAddress(int $addressId): void
    {
        $address = $this->requireCustomer()->addresses()->findOrFail($addressId);
        $this->editingAddressId = $address->id;
        $this->addressLabel = $address->label;
        $this->addressText = $address->address;
        $this->addressZone = (string) $address->zone;
    }

    public function deleteAddress(int $addressId): void
    {
        $customer = $this->requireCustomer();
        $address = $customer->addresses()->findOrFail($addressId);
        $wasDefault = $address->is_default;
        $address->delete();
        if ($wasDefault) {
            $customer->addresses()->first()?->forceFill(['is_default' => true])->save();
        }
        $this->notice = $this->locale === 'en' ? 'Address removed.' : 'ঠিকানা মুছে ফেলা হয়েছে।';
    }

    public function makeDefaultAddress(int $addressId): void
    {
        $customer = $this->requireCustomer();
        $customer->addresses()->update(['is_default' => false]);
        $customer->addresses()->findOrFail($addressId)->forceFill(['is_default' => true])->save();
    }

    /**
     * Reorder: copy a past order's lines into the online-order
     * cart (consumed by the online ordering flow, P2C-02).
     * Prices are re-resolved at checkout, never copied.
     */
    public function reorder(int $orderId): void
    {
        $customer = $this->requireCustomer();
        $order = $customer->orders()->with('items.modifiers')->findOrFail($orderId);

        $cart = $order->items->map(fn ($item) => [
            'product_id' => $item->product_id,
            'qty' => $item->qty,
            'modifiers' => $item->modifiers->pluck('modifier_id')->all(),
            'note' => (string) $item->note,
        ])->all();

        session(['online_cart:'.$this->tenantId => $cart]);
        $this->notice = $this->locale === 'en'
            ? 'Items added to your cart. Review and check out when ready.'
            : 'আইটেমগুলো কার্টে যোগ হয়েছে। দেখে অর্ডার করুন।';
    }

    public function startReview(int $orderId): void
    {
        $this->requireCustomer()->orders()->findOrFail($orderId);
        $this->reviewOrderId = $orderId;
        $this->reviewRating = 5;
        $this->reviewBody = '';
    }

    public function submitReview(): void
    {
        $customer = $this->requireCustomer();
        $order = $customer->orders()->findOrFail($this->reviewOrderId);
        try {
            app(ReviewService::class)->review($customer, $order, $this->reviewRating, $this->reviewBody);
            $this->reviewOrderId = null;
            $this->notice = $this->locale === 'en' ? 'Thank you for your review.' : 'আপনার রিভিউয়ের জন্য ধন্যবাদ।';
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? '';
        }
    }

    public function logout(): void
    {
        Auth::guard('customer')->logout();
        session()->invalidate();
        session()->regenerateToken();
        $this->redirectRoute('public.home', ['tenant' => $this->tenant()->slug]);
    }

    public function render()
    {
        $customer = $this->requireCustomer();

        return view('livewire.customers.account', [
            'tenant' => $this->tenant(),
            'customer' => $customer,
            'orders' => $customer->orders()->with('items')->latest('placed_at')->limit(20)->get(),
            'reviewedOrderIds' => Review::query()->where('customer_id', $customer->id)->pluck('order_id')->all(),
            'loyaltyBalance' => app(LoyaltyService::class)->balance($customer),
            'loyaltyHistory' => LoyaltyTransaction::query()->where('customer_id', $customer->id)->latest()->limit(20)->get(),
            'addresses' => $customer->addresses()->orderByDesc('is_default')->orderBy('id')->get(),
            'reservations' => Reservation::query()
                ->where('customer_id', $customer->id)
                ->with(['branch', 'table'])
                ->orderByDesc('reserved_for')
                ->limit(20)
                ->get(),
        ]);
    }
}
