<?php

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bridges Filament tenancy into Dinevara's TenantContext so the
 * BelongsToTenant global scope and role gates see the panel's tenant.
 */
class SyncFilamentTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            $tenantParam = $request->route('tenant');
            $tenant = $tenantParam instanceof Tenant
                ? $tenantParam
                : Tenant::query()->where((new Tenant)->getRouteKeyName(), $tenantParam)->first();
        }

        if ($tenant instanceof Tenant) {
            $context = app(TenantContext::class);
            $context->set($tenant);

            $membership = $request->user()?->memberships()
                ->withoutTenantScope()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->first();

            $context->setMembership($membership);
        }

        return $next($request);
    }
}
