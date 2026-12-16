<?php

namespace App\Modules\Tenancy;

use App\Modules\Platform\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant isolation for tenant-owned models.
 *
 * When a tenant context is resolved, every query is constrained to that
 * tenant and new records inherit its id. Platform-level code that must
 * cross tenants has to opt out explicitly with withoutTenantScope(),
 * which keeps cross-tenant access visible in code review.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query) {
            $tenantId = app(TenantContext::class)->id();

            if ($tenantId !== null) {
                $query->where($query->getModel()->getTable().'.tenant_id', $tenantId);
            }
        });

        static::creating(function (Model $model) {
            $tenantId = app(TenantContext::class)->id();

            if ($tenantId !== null && empty($model->getAttribute('tenant_id'))) {
                $model->setAttribute('tenant_id', $tenantId);
            }
        });
    }

    public function scopeWithoutTenantScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope('tenant');
    }

    /** Filament tenancy resolves ownership through this relationship. */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
