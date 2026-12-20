<?php

namespace App\Modules\Customers\Policies;

use App\Modules\Customers\Models\Review;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\RolePermissions;
use App\Modules\Tenancy\TenantContext;

/**
 * Review moderation (Phase 2C corrective pass): owner / manager
 * only, tenant-scoped, branch-assigned memberships limited to
 * their branch. Reviews are customer-authored, so staff can
 * moderate visibility but never create or delete them here.
 * The membership is always resolved for the user being
 * authorized, never borrowed from another user's context.
 */
class ReviewPolicy
{
    public function viewAny(User $user): bool
    {
        return RolePermissions::allows($this->membershipFor($user, app(TenantContext::class)->id()), 'reviews.moderate');
    }

    public function view(User $user, Review $review): bool
    {
        return $this->allowed($user, $review);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Review $review): bool
    {
        return $this->allowed($user, $review);
    }

    public function delete(User $user, Review $review): bool
    {
        return false;
    }

    private function allowed(User $user, Review $review): bool
    {
        if ($review->tenant_id !== app(TenantContext::class)->id()) {
            return false;
        }

        $membership = $this->membershipFor($user, $review->tenant_id);

        return RolePermissions::allows($membership, 'reviews.moderate')
            && ($membership->branch_id === null || $membership->branch_id === $review->branch_id);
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
