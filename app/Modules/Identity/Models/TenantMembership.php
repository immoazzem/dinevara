<?php

namespace App\Modules\Identity\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\BelongsToTenant;
use Database\Factories\TenantMembershipFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Hash;

class TenantMembership extends Model
{
    use BelongsToTenant, HasFactory;

    public const ROLES = ['owner', 'manager', 'cashier', 'waiter', 'kitchen', 'accountant'];

    protected $fillable = [
        'tenant_id', 'user_id', 'branch_id', 'role', 'status', 'pin_hash', 'invited_at', 'joined_at',
    ];

    protected function casts(): array
    {
        return [
            'invited_at' => 'datetime',
            'joined_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function setPin(string $pin): void
    {
        $this->pin_hash = Hash::make($pin);
    }

    public function verifyPin(string $pin): bool
    {
        return $this->pin_hash !== null && Hash::check($pin, $this->pin_hash);
    }

    protected static function newFactory(): TenantMembershipFactory
    {
        return TenantMembershipFactory::new();
    }
}
