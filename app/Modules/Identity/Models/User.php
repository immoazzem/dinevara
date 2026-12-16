<?php

namespace App\Modules\Identity\Models;

use App\Modules\Platform\Models\Tenant;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;

#[Fillable(['name', 'email', 'password', 'is_platform_admin'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasTenants
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_platform_admin' => 'boolean',
        ];
    }

    /** @return HasMany<TenantMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class);
    }

    /** @return BelongsToMany<Tenant, $this> */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_memberships')
            ->withPivot(['role', 'status', 'branch_id'])
            ->withTimestamps();
    }

    public function membershipFor(Tenant $tenant): ?TenantMembership
    {
        return $this->memberships()
            ->withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->first();
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() === 'platform') {
            return $this->is_platform_admin && config('tenancy.mode') !== 'single';
        }

        return $this->is_platform_admin || $this->memberships()->withoutTenantScope()->where('status', 'active')->exists();
    }

    /** @return Collection<int, Tenant> */
    public function getTenants(Panel $panel): Collection
    {
        return Tenant::query()
            ->whereIn('id', $this->memberships()->withoutTenantScope()->where('status', 'active')->pluck('tenant_id'))
            ->where('status', 'active')
            ->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $this->memberships()
            ->withoutTenantScope()
            ->where('tenant_id', $tenant->getKey())
            ->where('status', 'active')
            ->exists();
    }

    public function getDefaultTenant(Panel $panel): ?Model
    {
        return $this->getTenants($panel)->first();
    }
}
