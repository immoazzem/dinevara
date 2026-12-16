<?php

namespace App\Modules\Tenancy;

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Platform\Models\Tenant;

/**
 * Holds the tenant (and, for staff requests, the acting membership and
 * branch) resolved for the current request/job. Registered as a scoped
 * binding so it resets between requests and queue jobs.
 */
class TenantContext
{
    private ?Tenant $tenant = null;

    private ?TenantMembership $membership = null;

    private ?Branch $branch = null;

    public function set(Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    public function get(): ?Tenant
    {
        return $this->tenant;
    }

    public function id(): ?int
    {
        return $this->tenant?->id;
    }

    public function has(): bool
    {
        return $this->tenant !== null;
    }

    public function setMembership(?TenantMembership $membership): void
    {
        $this->membership = $membership;
    }

    public function membership(): ?TenantMembership
    {
        return $this->membership;
    }

    public function setBranch(?Branch $branch): void
    {
        $this->branch = $branch;
    }

    public function branch(): ?Branch
    {
        return $this->branch;
    }

    public function clear(): void
    {
        $this->tenant = null;
        $this->membership = null;
        $this->branch = null;
    }
}
