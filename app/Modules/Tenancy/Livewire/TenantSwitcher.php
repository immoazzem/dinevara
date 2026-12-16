<?php

namespace App\Modules\Tenancy\Livewire;

use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.staff')]
class TenantSwitcher extends Component
{
    public function switchTo(int $tenantId): void
    {
        abort_if(config('tenancy.mode') === 'single', 403, 'Tenant switching is disabled in single-tenant mode.');

        $membership = Auth::user()->memberships()
            ->withoutTenantScope()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->first();

        abort_unless($membership !== null, 403, 'Not a member of that tenant.');

        session([
            'tenant_id' => $tenantId,
            'acting_membership_id' => $membership->id,
        ]);

        $this->redirectRoute('staff.dashboard');
    }

    public function render()
    {
        $tenants = Auth::user()->getTenants(app('filament')->getPanel('admin'));

        return view('livewire.tenancy.tenant-switcher', [
            'tenants' => $tenants,
            'currentTenantId' => session('tenant_id'),
        ]);
    }
}
