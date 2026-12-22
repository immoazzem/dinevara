<?php

namespace App\Modules\Ordering\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryZone extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'branch_id', 'name_en', 'name_bn',
        'fee_minor', 'min_order_minor', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'fee_minor' => 'integer',
            'min_order_minor' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
