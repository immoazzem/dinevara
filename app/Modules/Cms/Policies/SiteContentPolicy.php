<?php

namespace App\Modules\Cms\Policies;

use App\Modules\Cms\Models\SiteContent;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\RolePermissions;
use App\Modules\Tenancy\TenantContext;

/**
 * Website content is editable only by active owners/managers of the
 * current tenant (role matrix ability cms.edit). Suspended members,
 * other roles and members of other tenants are denied.
 */
class SiteContentPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canEdit($user);
    }

    public function view(User $user, SiteContent $content): bool
    {
        return $this->canEdit($user) && $content->tenant_id === app(TenantContext::class)->id();
    }

    public function create(User $user): bool
    {
        return $this->canEdit($user);
    }

    public function update(User $user, SiteContent $content): bool
    {
        return $this->view($user, $content);
    }

    public function delete(User $user, SiteContent $content): bool
    {
        return $this->view($user, $content);
    }

    private function canEdit(User $user): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        return RolePermissions::allows(app(TenantContext::class)->membership(), 'cms.edit');
    }
}
