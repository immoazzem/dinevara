<?php

namespace App\Modules\Platform\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;

class TenantPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_platform_admin;
    }

    public function view(User $user, Tenant $tenant): bool
    {
        return $user->is_platform_admin;
    }

    public function create(User $user): bool
    {
        return $user->is_platform_admin;
    }

    public function update(User $user, Tenant $tenant): bool
    {
        return $user->is_platform_admin;
    }

    public function delete(User $user, Tenant $tenant): bool
    {
        return $user->is_platform_admin;
    }
}
