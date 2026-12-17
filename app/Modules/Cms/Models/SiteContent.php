<?php

namespace App\Modules\Cms\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One editable section of a tenant's public website, per locale.
 * `content` holds the working draft; the public site renders the
 * latest published revision.
 *
 * @property string $section_key
 * @property string $locale
 * @property array<string, mixed> $content
 * @property bool $is_published
 * @property int $version
 */
class SiteContent extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'section_key', 'locale', 'content', 'is_published', 'published_at', 'version',
    ];

    protected function casts(): array
    {
        return [
            'content' => 'array',
            'is_published' => 'boolean',
            'published_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** @return HasMany<SiteContentRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(SiteContentRevision::class)->orderByDesc('revision_no');
    }

    public function latestRevision(): ?SiteContentRevision
    {
        return $this->revisions()->first();
    }
}
