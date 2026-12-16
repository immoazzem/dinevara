<?php

namespace App\Modules\Identity\Livewire;

use App\Modules\Identity\Actions\PinSwitch as PinSwitchAction;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.staff')]
class PinSwitch extends Component
{
    public ?int $membershipId = null;

    public string $pin = '';

    public function switch(PinSwitchAction $action): void
    {
        $this->validate([
            'membershipId' => ['required', 'integer'],
            'pin' => ['required', 'string', 'min:4', 'max:8'],
        ]);

        $action->execute(Auth::user(), $this->membershipId, $this->pin);

        $this->redirectRoute('staff.dashboard');
    }

    public function render()
    {
        $tenant = app(TenantContext::class)->get();

        $memberships = $tenant
            ? TenantMembership::query()->withoutTenantScope()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->whereNotNull('pin_hash')
                ->with('user')
                ->get()
            : collect();

        return view('livewire.identity.pin-switch', ['memberships' => $memberships]);
    }
}
