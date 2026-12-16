<?php

namespace App\Modules\Tenancy\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\RolePermissions;
use App\Modules\Tenancy\Models\TenantSetting;
use App\Modules\Tenancy\TenantContext;

class TenantSettingPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'tenant.settings.view');
    }

    public function view(User $user, TenantSetting $setting): bool
    {
        return $this->allows($user, 'tenant.settings.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'tenant.settings.manage');
    }

    public function update(User $user, TenantSetting $setting): bool
    {
        return $this->allows($user, 'tenant.settings.manage');
    }

    public function delete(User $user, TenantSetting $setting): bool
    {
        return $this->allows($user, 'tenant.settings.manage');
    }

    private function allows(User $user, string $ability): bool
    {
        return $user->is_platform_admin
            || RolePermissions::allows(app(TenantContext::class)->membership(), $ability);
    }
}
