<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks access when no tenant is resolved or the user is not an active
 * member of it. Platform admins bypass membership but still need a
 * resolved tenant, so cross-tenant work stays explicit.
 */
class EnsureTenantMembership
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $tenant = app(TenantContext::class)->get();

        abort_unless($user && $tenant, 403, 'No tenant context.');

        if (! $user->is_platform_admin) {
            $isMember = $user->memberships()
                ->withoutTenantScope()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->exists();

            abort_unless($isMember, 403, 'Not a member of this tenant.');
        }

        return $next($request);
    }
}
