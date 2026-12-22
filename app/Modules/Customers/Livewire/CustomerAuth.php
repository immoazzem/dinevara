<?php

namespace App\Modules\Customers\Livewire;

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\OtpService;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Support\BdPhone;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Phone-first customer login/registration (P2C-01): phone + OTP,
 * with an optional password path for customers who set one.
 * Accounts are tenant-scoped — the same phone may register at
 * different restaurants independently.
 */
#[Layout('layouts.guest')]
class CustomerAuth extends Component
{
    #[Locked]
    public int $tenantId;

    public string $locale = 'bn';

    public string $step = 'phone'; // phone | otp | password

    public string $phone = '';

    public string $name = '';

    public string $code = '';

    public string $password = '';

    public string $notice = '';

    public bool $isNewCustomer = false;

    public function mount(string $tenant): void
    {
        $tenantModel = Tenant::where('slug', $tenant)->firstOrFail();
        app(TenantContext::class)->set($tenantModel);
        $this->tenantId = $tenantModel->id;
        $this->locale = session('customer_locale:'.$tenantModel->id, $tenantModel->default_locale ?? 'bn');

        if (Auth::guard('customer')->check()) {
            $this->redirectRoute('public.account', ['tenant' => $tenantModel->slug]);
        }
    }

    private function tenant(): Tenant
    {
        return Tenant::findOrFail($this->tenantId);
    }

    public function setLocale(string $locale): void
    {
        $this->locale = in_array($locale, ['bn', 'en'], true) ? $locale : 'bn';
        session(['customer_locale:'.$this->tenantId => $this->locale]);
    }

    public function requestCode(): void
    {
        app(TenantContext::class)->set($this->tenant());
        $normalized = BdPhone::normalize($this->phone);
        if ($normalized === null) {
            $this->notice = $this->locale === 'en'
                ? 'Please enter a valid Bangladeshi mobile number.'
                : 'সঠিক বাংলাদেশি মোবাইল নম্বর দিন।';

            return;
        }

        $limiterKey = 'customer-otp:'.$this->tenantId.':'.$normalized;
        if (RateLimiter::tooManyAttempts($limiterKey, 3)) {
            $this->notice = $this->locale === 'en'
                ? 'Too many code requests. Please wait a minute.'
                : 'অনেকবার কোড চাওয়া হয়েছে। এক মিনিট অপেক্ষা করুন।';

            return;
        }
        RateLimiter::hit($limiterKey, 60);

        $this->phone = $normalized;
        $this->isNewCustomer = ! Customer::query()->where('phone', $normalized)->exists();
        app(OtpService::class)->issue($this->tenantId, $normalized);
        $this->step = 'otp';
        $this->notice = '';
    }

    public function verifyCode(): void
    {
        app(TenantContext::class)->set($this->tenant());
        $normalized = BdPhone::normalize($this->phone);
        if ($normalized === null || ! app(OtpService::class)->verify($this->tenantId, $normalized, trim($this->code))) {
            $this->notice = $this->locale === 'en'
                ? 'That code is not correct or has expired.'
                : 'কোডটি সঠিক নয় অথবা মেয়াদ শেষ হয়ে গেছে।';

            return;
        }

        $customer = Customer::query()->where('phone', $normalized)->first();
        if ($customer === null) {
            if (trim($this->name) === '') {
                $this->notice = $this->locale === 'en' ? 'Please tell us your name.' : 'আপনার নামটি বলুন।';

                return;
            }
            $customer = Customer::create([
                'tenant_id' => $this->tenantId,
                'name' => trim($this->name),
                'phone' => $normalized,
            ]);
        }

        Auth::guard('customer')->login($customer);
        session()->regenerate();
        $this->redirectRoute('public.account', ['tenant' => $this->tenant()->slug]);
    }

    public function loginWithPassword(): void
    {
        app(TenantContext::class)->set($this->tenant());
        $normalized = BdPhone::normalize($this->phone);
        $customer = $normalized === null ? null : Customer::query()->where('phone', $normalized)->first();

        if ($customer === null || $customer->password === null
            || ! Auth::guard('customer')->attempt(['id' => $customer->id, 'password' => $this->password])) {
            $this->notice = $this->locale === 'en'
                ? 'Phone or password is not correct.'
                : 'মোবাইল নম্বর বা পাসওয়ার্ড সঠিক নয়।';

            return;
        }

        session()->regenerate();
        $this->redirectRoute('public.account', ['tenant' => $this->tenant()->slug]);
    }

    public function usePassword(): void
    {
        $this->step = 'password';
        $this->notice = '';
    }

    public function useCode(): void
    {
        $this->step = 'phone';
        $this->notice = '';
    }

    public function render()
    {
        return view('livewire.customers.auth', ['tenant' => $this->tenant()]);
    }
}
