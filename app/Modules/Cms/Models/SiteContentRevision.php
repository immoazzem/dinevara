<?php

namespace App\Modules\Cms\Models;

use App\Modules\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable snapshot created on every publish. Rollback republishes
 * an older revision as a new revision, never edits history.
 *
 * @property int $revision_no
 * @property array<string, mixed> $content
 */
class SiteContentRevision extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = [
        'tenant_id', 'site_content_id', 'revision_no', 'content', 'change_note', 'edited_by_membership_id', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'content' => 'array',
            'revision_no' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SiteContent, $this> */
    public function siteContent(): BelongsTo
    {
        return $this->belongsTo(SiteContent::class);
    }
}
