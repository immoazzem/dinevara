<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks access when no tenant is resolved or the user is not an active
 * member of it. Resolves the acting membership (PIN fast-switch may have
 * set one in the session) and the acting branch, enforcing branch
 * assignment: a membership pinned to one branch cannot act on another.
 * Platform admins bypass membership but still need a resolved tenant.
 */
class EnsureTenantMembership
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $context = app(TenantContext::class);
        $tenant = $context->get();

        abort_unless($user && $tenant, 403, 'No tenant context.');

        if ($user->is_platform_admin) {
            return $next($request);
        }

        $membership = null;

        // PIN fast-switch: the acting membership may belong to another staff
        // member on this shared terminal. The session value is only ever set
        // by login or by a verified PIN switch, so it is trusted here.
        if ($request->hasSession() && $request->session()->has('acting_membership_id')) {
            $membership = TenantMembership::query()
                ->withoutTenantScope()
                ->whereKey($request->session()->get('acting_membership_id'))
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->first();
        }

        $membership ??= $user->memberships()
            ->withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->first();

        abort_unless($membership !== null, 403, 'Not a member of this tenant.');

        $context->setMembership($membership);

        $branch = $request->route('branch');

        if ($branch !== null) {
            $branchId = is_object($branch) ? $branch->getKey() : (int) $branch;

            abort_unless(
                $membership->branch_id === null || $membership->branch_id === $branchId,
                403,
                'Not assigned to this branch.',
            );

            $context->setBranch(is_object($branch) ? $branch : $membership->branch);
        } elseif ($membership->branch_id !== null) {
            $context->setBranch($membership->branch);
        }

        return $next($request);
    }
}
