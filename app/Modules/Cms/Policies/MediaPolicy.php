<?php

namespace App\Modules\Cms\Policies;

use App\Modules\Cms\Models\Media;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\RolePermissions;
use App\Modules\Tenancy\TenantContext;

/**
 * Media library management follows the same cms.edit ability as
 * site content: active owners/managers of the current tenant only.
 */
class MediaPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canEdit($user);
    }

    public function view(User $user, Media $media): bool
    {
        return $this->canEdit($user) && $media->tenant_id === app(TenantContext::class)->id();
    }

    public function create(User $user): bool
    {
        return $this->canEdit($user);
    }

    public function update(User $user, Media $media): bool
    {
        return $this->view($user, $media);
    }

    public function delete(User $user, Media $media): bool
    {
        return $this->view($user, $media);
    }

    private function canEdit(User $user): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        return RolePermissions::allows(app(TenantContext::class)->membership(), 'cms.edit');
    }
}
