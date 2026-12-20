<?php

namespace App\Modules\Customers\Livewire;

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\OtpService;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Support\BdPhone;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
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

        // Only bounce to the account page when the signed-in
        // customer belongs to THIS restaurant; a session from
        // another tenant must see this tenant's login form, not
        // loop between login and account.
        $signedIn = Auth::guard('customer')->user();
        if ($signedIn instanceof Customer && $signedIn->tenant_id === $tenantModel->id) {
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

        // Bound verification attempts per phone + IP on top of the
        // per-code attempt cap inside OtpService.
        $limiterKey = 'customer-otp-verify:'.$this->tenantId.':'.($normalized ?? 'invalid').':'.request()->ip();
        if (RateLimiter::tooManyAttempts($limiterKey, 10)) {
            $this->notice = $this->locale === 'en'
                ? 'Too many attempts. Please wait a minute.'
                : 'অনেকবার চেষ্টা হয়েছে। এক মিনিট অপেক্ষা করুন।';

            return;
        }
        RateLimiter::hit($limiterKey, 60);

        // Validate the new-customer name BEFORE consuming the
        // code, so a correct code is never burned by a missing
        // name.
        $existing = $normalized === null ? null : Customer::query()->where('phone', $normalized)->first();
        if ($normalized !== null && $existing === null && trim($this->name) === '') {
            $this->notice = $this->locale === 'en' ? 'Please tell us your name.' : 'আপনার নামটি বলুন।';

            return;
        }

        if ($normalized === null || ! app(OtpService::class)->verify($this->tenantId, $normalized, trim($this->code))) {
            $this->notice = $this->locale === 'en'
                ? 'That code is not correct or has expired.'
                : 'কোডটি সঠিক নয় অথবা মেয়াদ শেষ হয়ে গেছে।';

            return;
        }

        $customer = $existing;
        if ($customer === null) {
            $customer = Customer::create([
                'tenant_id' => $this->tenantId,
                'name' => trim($this->name),
                'phone' => $normalized,
                'status' => 'active',
            ]);
        }

        if ($customer->fresh()->status !== 'active') {
            $this->notice = $this->locale === 'en'
                ? 'This account is not active. Please contact the restaurant.'
                : 'এই অ্যাকাউন্টটি সক্রিয় নয়। রেস্তোরাঁর সঙ্গে যোগাযোগ করুন।';

            return;
        }

        Auth::guard('customer')->login($customer);
        session()->regenerate();
        $this->redirectRoute('public.account', ['tenant' => $this->tenant()->slug]);
    }

    public function loginWithPassword(): void
    {
        app(TenantContext::class)->set($this->tenant());
        $normalized = BdPhone::normalize($this->phone);

        // Rate-limit credential attempts per phone + IP.
        $limiterKey = 'customer-password:'.$this->tenantId.':'.($normalized ?? 'invalid').':'.request()->ip();
        if (RateLimiter::tooManyAttempts($limiterKey, 5)) {
            $this->notice = $this->locale === 'en'
                ? 'Too many attempts. Please wait a minute.'
                : 'অনেকবার চেষ্টা হয়েছে। এক মিনিট অপেক্ষা করুন।';

            return;
        }
        RateLimiter::hit($limiterKey, 60);

        $customer = $normalized === null ? null : Customer::query()->where('phone', $normalized)->first();

        // Always run a bcrypt comparison (against a dummy hash
        // when the account or password is missing) so response
        // timing does not reveal registered numbers.
        $hash = ($customer !== null && $customer->password !== null) ? $customer->password : '$2y$12$Bqqf4nZXAWwFlBaM.wW8m.RRtcz86AQyNUhvCcQeheGjnleaVsk6q';
        $passwordOk = Hash::check($this->password, $hash);

        if ($customer === null || $customer->password === null || ! $passwordOk || $customer->status !== 'active') {
            $this->notice = $this->locale === 'en'
                ? 'Phone or password is not correct.'
                : 'মোবাইল নম্বর বা পাসওয়ার্ড সঠিক নয়।';

            return;
        }

        Auth::guard('customer')->login($customer);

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
