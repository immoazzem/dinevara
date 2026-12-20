<?php

namespace App\Modules\Customers\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CustomerOtp extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'phone', 'code_hash', 'purpose', 'attempts',
        'expires_at', 'consumed_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }
}
