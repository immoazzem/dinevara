<?php

namespace App\Modules\Ordering\Policies;

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\RolePermissions;
use App\Modules\Ordering\Models\DeliveryZone;
use App\Modules\Tenancy\TenantContext;

/**
 * Delivery-zone management (Phase 2C corrective pass): owner /
 * manager only, tenant-scoped, and branch-assigned memberships
 * may only touch their own branch's zones. The membership is
 * always resolved for the user being authorized, never borrowed
 * from another user's context.
 */
class DeliveryZonePolicy
{
    public function viewAny(User $user): bool
    {
        return RolePermissions::allows($this->membershipFor($user, app(TenantContext::class)->id()), 'delivery.zones.manage');
    }

    public function view(User $user, DeliveryZone $zone): bool
    {
        return $this->allowed($user, $zone);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, DeliveryZone $zone): bool
    {
        return $this->allowed($user, $zone);
    }

    public function delete(User $user, DeliveryZone $zone): bool
    {
        return $this->allowed($user, $zone);
    }

    private function allowed(User $user, DeliveryZone $zone): bool
    {
        if ($zone->tenant_id !== app(TenantContext::class)->id()) {
            return false;
        }

        $membership = $this->membershipFor($user, $zone->tenant_id);

        return RolePermissions::allows($membership, 'delivery.zones.manage')
            && ($membership->branch_id === null || $membership->branch_id === $zone->branch_id);
    }

    private function membershipFor(User $user, ?int $tenantId): ?TenantMembership
    {
        if ($tenantId === null) {
            return null;
        }

        $contextMembership = app(TenantContext::class)->membership();
        if ($contextMembership !== null && $contextMembership->user_id === $user->id && $contextMembership->tenant_id === $tenantId) {
            return $contextMembership;
        }

        return $user->memberships()->where('tenant_id', $tenantId)->first();
    }
}
