<?php

namespace App\Modules\Floor\Livewire;

use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Actions\ReservationActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\Reservation;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use App\Support\BdPhone;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Public reservation booking + manage-by-token (P2C-03).
 */
#[Layout('layouts.guest')]
class ReservationBooking extends Component
{
    #[Locked]
    public int $tenantId;

    public string $locale = 'bn';

    public ?int $branchId = null;

    public string $date = '';

    public string $time = '19:00';

    public int $partySize = 2;

    public string $name = '';

    public string $phone = '';

    public string $notes = '';

    public string $notice = '';

    public ?string $confirmedToken = null;

    public bool $waitlistMode = false;

    public function mount(string $tenant, ?string $token = null): void
    {
        $tenantModel = Tenant::where('slug', $tenant)->firstOrFail();
        app(TenantContext::class)->set($tenantModel);
        $this->tenantId = $tenantModel->id;
        $this->locale = session('customer_locale:'.$tenantModel->id, $tenantModel->default_locale ?? 'bn');
        $this->branchId = $tenantModel->branches()->orderBy('id')->value('id');
        $this->date = now()->addDay()->toDateString();

        $customer = $this->customer();
        if ($customer !== null) {
            $this->name = $customer->name;
            $this->phone = $customer->phone;
        }

        if ($token !== null) {
            $this->confirmedToken = $token;
        }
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

    public function setLocale(string $locale): void
    {
        $this->locale = in_array($locale, ['bn', 'en'], true) ? $locale : 'bn';
        session(['customer_locale:'.$this->tenantId => $this->locale]);
    }

    public function book(): void
    {
        app(TenantContext::class)->set($this->tenant());
        $branch = Branch::findOrFail($this->branchId);
        $phone = BdPhone::normalize($this->phone);
        if (trim($this->name) === '' || $phone === null) {
            $this->notice = $this->locale === 'en'
                ? 'Please give your name and a valid mobile number.'
                : 'আপনার নাম ও সঠিক মোবাইল নম্বর দিন।';

            return;
        }

        // Public booking abuse guard: bound submissions per
        // phone + IP so tables cannot be blocked in bulk.
        $limiterKey = 'reservation-book:'.$this->tenantId.':'.$phone.':'.request()->ip();
        if (RateLimiter::tooManyAttempts($limiterKey, 5)) {
            $this->notice = $this->locale === 'en'
                ? 'Too many booking attempts. Please wait a minute.'
                : 'অনেকবার বুকিংয়ের চেষ্টা হয়েছে। এক মিনিট অপেক্ষা করুন।';

            return;
        }
        RateLimiter::hit($limiterKey, 60);

        $reservedFor = Carbon::parse($this->date.' '.$this->time, config('app.timezone'));

        try {
            if ($this->waitlistMode) {
                app(ReservationActions::class)->joinWaitlist($branch, trim($this->name), $phone, $this->partySize);
                $this->notice = $this->locale === 'en'
                    ? 'You are on the waitlist. We will call you when a table is ready.'
                    : 'আপনি ওয়েটলিস্টে আছেন। টেবিল প্রস্তুত হলে আমরা কল করব।';
                $this->waitlistMode = false;

                return;
            }

            $reservation = app(ReservationActions::class)->book(
                $branch, trim($this->name), $phone, $this->partySize, $reservedFor,
                $this->customer(), trim($this->notes) !== '' ? trim($this->notes) : null,
            );
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? '';
            $this->waitlistMode = true;

            return;
        }

        $this->confirmedToken = $reservation->manage_token;
        $this->notice = '';
    }

    public function cancelReservation(): void
    {
        app(TenantContext::class)->set($this->tenant());
        $reservation = Reservation::query()->where('manage_token', $this->confirmedToken)->firstOrFail();
        try {
            app(ReservationActions::class)->cancel($reservation);
            $this->notice = $this->locale === 'en' ? 'Reservation cancelled.' : 'রিজার্ভেশন বাতিল হয়েছে।';
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? '';
        }
    }

    public function render()
    {
        $reservation = $this->confirmedToken !== null
            ? Reservation::query()->where('manage_token', $this->confirmedToken)->with(['branch', 'table'])->first()
            : null;

        return view('livewire.floor.reservation-booking', [
            'tenant' => $this->tenant(),
            'branches' => $this->tenant()->branches()->orderBy('id')->get(),
            'reservation' => $reservation,
        ]);
    }
}
