<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the current tenant from (in order):
 *  1. the `X-Tenant-Slug` header (API/tests),
 *  2. the session's selected tenant id (staff UI),
 *  3. the authenticated user's first active membership.
 * Membership enforcement lives in EnsureTenantMembership.
 */
class ResolveTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(TenantContext::class);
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
                ->with('tenant')
                ->first()?->tenant;
        }

        if ($tenant) {
            $context->set($tenant);
        }

        return $next($request);
    }
}
