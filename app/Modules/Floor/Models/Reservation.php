<?php

namespace App\Modules\Floor\Models;

use App\Modules\Customers\Models\Customer;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Reservation extends Model
{
    use BelongsToTenant;

    public const STATUSES = ['confirmed', 'seated', 'completed', 'cancelled', 'no_show'];

    protected $fillable = [
        'tenant_id', 'branch_id', 'customer_id', 'name', 'phone',
        'party_size', 'reserved_for', 'status', 'table_id', 'notes',
        'manage_token', 'version',
    ];

    protected function casts(): array
    {
        return [
            'reserved_for' => 'datetime',
            'party_size' => 'integer',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<DiningTable, $this> */
    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'table_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'confirmed';
    }
}
