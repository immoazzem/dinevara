<?php

namespace App\Modules\Cms\Models;

use App\Modules\Floor\Models\Branch;
use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Tenant-scoped uploaded image with responsive variants and
 * bilingual alt text (spec P2A-04).
 *
 * @property string $disk
 * @property string $path
 * @property string $mime
 * @property array<string, string>|null $variants
 */
class Media extends Model
{
    use BelongsToTenant;

    protected $table = 'media';

    protected $fillable = [
        'tenant_id', 'branch_id', 'disk', 'path', 'mime', 'size', 'width', 'height',
        'variants', 'alt_en', 'alt_bn', 'uploaded_by_membership_id',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'variants' => 'array',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function url(?string $variant = null): string
    {
        $path = $variant !== null ? ($this->variants[$variant] ?? $this->path) : $this->path;

        return Storage::disk($this->disk)->url($path);
    }

    /** srcset attribute value across generated variants. */
    public function srcset(): string
    {
        if (! $this->variants) {
            return $this->url();
        }

        $parts = [];
        foreach (['thumb' => 400, 'medium' => 900, 'large' => 1600] as $name => $width) {
            if (isset($this->variants[$name])) {
                $parts[] = $this->url($name).' '.$width.'w';
            }
        }

        return $parts === [] ? $this->url() : implode(', ', $parts);
    }

    public function alt(string $locale): string
    {
        return $locale === 'en'
            ? ($this->alt_en ?? $this->alt_bn ?? '')
            : ($this->alt_bn ?? $this->alt_en ?? '');
    }
}
