<?php

namespace App\Modules\Menu\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $name_en
 * @property int $price_delta_minor
 * @property bool $is_available
 * @property int $modifier_group_id
 */
class Modifier extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'modifier_group_id', 'name_en', 'name_bn', 'price_delta_minor', 'is_available'];

    protected function casts(): array
    {
        return ['price_delta_minor' => 'integer', 'is_available' => 'boolean'];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ModifierGroup::class, 'modifier_group_id');
    }

    public function name(string $locale = 'bn'): string
    {
        return $locale === 'en' ? $this->name_en : $this->name_bn;
    }
}
