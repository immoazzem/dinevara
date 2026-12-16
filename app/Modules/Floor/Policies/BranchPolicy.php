<?php

namespace App\Modules\Floor\Policies;

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\RolePermissions;
use App\Modules\Tenancy\TenantContext;

class BranchPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'tenant.settings.view');
    }

    public function view(User $user, Branch $branch): bool
    {
        return $this->allows($user, 'tenant.settings.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'tenant.settings.manage');
    }

    public function update(User $user, Branch $branch): bool
    {
        return $this->allows($user, 'tenant.settings.manage');
    }

    public function delete(User $user, Branch $branch): bool
    {
        return $this->allows($user, 'tenant.settings.manage');
    }

    private function allows(User $user, string $ability): bool
    {
        return $user->is_platform_admin
            || RolePermissions::allows(app(TenantContext::class)->membership(), $ability);
    }
}
