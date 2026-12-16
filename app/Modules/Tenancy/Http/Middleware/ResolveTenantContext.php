<?php

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the current tenant.
 *
 * Single-tenant mode (TENANCY_MODE=single) pins the tenant from
 * configuration and ignores headers, session and memberships.
 *
 * Multi-tenant mode resolves from (in order):
 *  1. the `X-Tenant-Slug` header (API/tests),
 *  2. the session's selected tenant id (staff UI / tenant switcher),
 *  3. the authenticated user's first active membership.
 *
 * Membership enforcement lives in EnsureTenantMembership.
 */
class ResolveTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(TenantContext::class);

        if (config('tenancy.mode') === 'single') {
            $tenant = Tenant::query()
                ->where('slug', config('tenancy.single_tenant_slug'))
                ->where('status', 'active')
                ->first();

            abort_unless($tenant !== null, 503, 'Single-tenant deployment is not configured.');

            $context->set($tenant);

            return $next($request);
        }

        $tenant = null;

        if ($slug = $request->header('X-Tenant-Slug')) {
            $tenant = Tenant::query()->where('slug', $slug)->where('status', 'active')->first();
        }

        if (! $tenant && $request->hasSession() && $request->session()->has('tenant_id')) {
            $tenant = Tenant::query()->whereKey($request->session()->get('tenant_id'))->where('status', 'active')->first();
        }

        if (! $tenant && $request->user()) {
            $tenant = $request->user()->memberships()
                ->withoutTenantScope()
                ->where('status', 'active')
                ->orderBy('id')
                ->with('tenant')
                ->first()?->tenant;
        }

        if ($tenant) {
            $context->set($tenant);

            // Resolve the acting membership (without enforcing it) so
            // Gate checks also work on requests that only run this
            // middleware — notably Livewire update requests, which do
            // not re-run the page route's tenant.member middleware.
            // Enforcement (403 for non-members) stays in
            // EnsureTenantMembership on staff page routes.
            $user = $request->user();
            if ($user && ! $user->is_platform_admin) {
                $membership = null;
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

                if ($membership) {
                    $context->setMembership($membership);
                    if ($membership->branch_id !== null) {
                        $context->setBranch($membership->branch);
                    }
                }
            }
        }

        return $next($request);
    }
}
