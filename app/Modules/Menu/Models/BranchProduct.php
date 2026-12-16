<?php

namespace App\Modules\Menu\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $branch_id
 * @property int|null $price_override_minor
 * @property bool $is_available
 */
class BranchProduct extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'branch_id', 'product_id', 'price_override_minor', 'is_available'];

    protected function casts(): array
    {
        return ['price_override_minor' => 'integer', 'is_available' => 'boolean'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
