<?php

namespace App\Modules\Identity\Livewire;

use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.staff')]
class Login extends Component
{
    public string $email = '';

    public string $password = '';

    public function login(): void
    {
        $this->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt(['email' => $this->email, 'password' => $this->password])) {
            $this->addError('email', 'These credentials do not match our records.');

            return;
        }

        session()->regenerate();

        $user = Auth::user();
        $membership = $user->memberships()
            ->withoutTenantScope()
            ->where('status', 'active')
            ->first();

        if ($membership) {
            session([
                'tenant_id' => $membership->tenant_id,
                'acting_membership_id' => $membership->id,
            ]);
        }

        $this->redirectRoute('staff.dashboard');
    }

    public function render()
    {
        return view('livewire.identity.login');
    }
}
