<?php

namespace App\Modules\Billing\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $method
 * @property int $amount_minor
 * @property int|null $tendered_minor
 * @property int|null $change_minor
 * @property string $status
 */
class Payment extends Model
{
    use BelongsToTenant;

    public const METHODS = ['cash', 'bkash', 'nagad', 'card', 'bank'];

    protected $fillable = [
        'tenant_id', 'branch_id', 'cash_register_session_id', 'method', 'amount_minor',
        'tendered_minor', 'change_minor', 'reference', 'status',
        'received_by_membership_id', 'received_at', 'business_date', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'business_date' => 'date'];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<CashRegisterSession, $this> */
    public function cashRegisterSession(): BelongsTo
    {
        return $this->belongsTo(CashRegisterSession::class);
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /** Cash actually kept in the drawer: tendered minus change (spec 8.5). */
    public function cashKeptMinor(): int
    {
        if ($this->method !== 'cash') {
            return 0;
        }

        return ($this->tendered_minor ?? $this->amount_minor) - ($this->change_minor ?? 0);
    }
}
