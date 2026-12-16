<?php

namespace App\Modules\Identity\Policies;

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\RolePermissions;
use App\Modules\Tenancy\TenantContext;

class TenantMembershipPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'staff.view');
    }

    public function view(User $user, TenantMembership $membership): bool
    {
        return $this->allows($user, 'staff.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'staff.manage');
    }

    public function update(User $user, TenantMembership $membership): bool
    {
        return $this->allows($user, 'staff.manage');
    }

    public function delete(User $user, TenantMembership $membership): bool
    {
        return $user->is_platform_admin
            || app(TenantContext::class)->membership()?->role === 'owner';
    }

    private function allows(User $user, string $ability): bool
    {
        return $user->is_platform_admin
            || RolePermissions::allows(app(TenantContext::class)->membership(), $ability);
    }
}
