<?php

namespace App\Modules\Platform\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Tenancy\Models\TenantSetting;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'slug', 'status', 'default_locale', 'timezone', 'currency', 'version',
    ];

    /**
     * Tenant-aware URLs (Filament panel) use the slug, so an unknown
     * segment resolves to a 404 instead of a database type error on
     * the integer primary key.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }

    /** @return HasMany<Branch, $this> */
    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /** @return HasMany<TenantMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class);
    }

    /** @return HasMany<TenantSetting, $this> */
    public function settings(): HasMany
    {
        return $this->hasMany(TenantSetting::class);
    }

    public function setting(string $key, mixed $default = null, ?int $branchId = null): mixed
    {
        $row = $this->settings()
            ->where('key', $key)
            ->where('branch_id', $branchId)
            ->first();

        return $row !== null ? $row->value : $default;
    }

    protected static function newFactory(): TenantFactory
    {
        return TenantFactory::new();
    }
}
