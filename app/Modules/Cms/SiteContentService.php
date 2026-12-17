<?php

namespace App\Modules\Cms;

use App\Modules\Cms\Models\SiteContent;
use App\Modules\Cms\Models\SiteContentRevision;
use App\Modules\Platform\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owner-editable public-site content (spec P2A-02). Drafts live on
 * the site_contents row; publishing snapshots the draft into an
 * immutable revision. The public site only ever renders published
 * revisions, so owners can edit safely and roll back.
 */
class SiteContentService
{
    /** @var array<int, string> */
    public const SECTIONS = ['hero', 'today', 'highlights', 'about', 'gallery', 'offers', 'visit'];

    /** @var array<int, string> */
    public const LOCALES = ['bn', 'en'];

    public function draft(Tenant $tenant, string $section, string $locale): SiteContent
    {
        $this->assertSectionLocale($section, $locale);

        return SiteContent::withoutTenantScope()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'section_key' => $section, 'locale' => $locale],
            ['content' => [], 'version' => 1],
        );
    }

    /** @param array<string, mixed> $content */
    public function saveDraft(Tenant $tenant, string $section, string $locale, array $content): SiteContent
    {
        $row = $this->draft($tenant, $section, $locale);
        $row->update(['content' => $content]);

        return $row->fresh();
    }

    /** Snapshot the current draft as a new published revision. */
    public function publish(Tenant $tenant, string $section, string $locale, ?int $membershipId = null, ?string $changeNote = null): SiteContentRevision
    {
        $row = $this->draft($tenant, $section, $locale);

        return DB::transaction(function () use ($row, $membershipId, $changeNote) {
            $locked = SiteContent::withoutTenantScope()->lockForUpdate()->findOrFail($row->id);
            $next = (int) SiteContentRevision::withoutTenantScope()
                ->where('site_content_id', $locked->id)->max('revision_no') + 1;

            $revision = SiteContentRevision::withoutTenantScope()->create([
                'tenant_id' => $locked->tenant_id,
                'site_content_id' => $locked->id,
                'revision_no' => $next,
                'content' => $locked->content,
                'change_note' => $changeNote,
                'edited_by_membership_id' => $membershipId,
                'created_at' => now(),
            ]);

            $locked->update([
                'is_published' => true,
                'published_at' => now(),
                'version' => $next,
            ]);

            return $revision;
        });
    }

    public function unpublish(Tenant $tenant, string $section, string $locale): void
    {
        $this->draft($tenant, $section, $locale)->update(['is_published' => false]);
    }

    /** Republish an older revision as a new revision (history is never edited). */
    public function rollback(SiteContentRevision $revision, ?int $membershipId = null): SiteContentRevision
    {
        $row = SiteContent::withoutTenantScope()->findOrFail($revision->site_content_id);
        $row->update(['content' => $revision->content]);

        $tenant = Tenant::findOrFail($row->tenant_id);

        return $this->publish($tenant, $row->section_key, $row->locale, $membershipId, 'Rollback to revision '.$revision->revision_no);
    }

    /**
     * Published content for rendering, with Bengali-first fallback:
     * requested locale, then bn, then en. Null when unpublished.
     *
     * @return array<string, mixed>|null
     */
    public function published(Tenant $tenant, string $section, string $locale): ?array
    {
        foreach (array_unique([$locale, 'bn', 'en']) as $candidate) {
            $row = SiteContent::withoutTenantScope()
                ->where('tenant_id', $tenant->id)
                ->where('section_key', $section)
                ->where('locale', $candidate)
                ->where('is_published', true)
                ->first();

            $revision = $row?->latestRevision();
            if ($revision !== null) {
                return $revision->content;
            }
        }

        return null;
    }

    /**
     * All published sections for a locale, keyed by section.
     *
     * @return array<string, array<string, mixed>>
     */
    public function publishedSections(Tenant $tenant, string $locale): array
    {
        $sections = [];
        foreach (self::SECTIONS as $section) {
            $content = $this->published($tenant, $section, $locale);
            if ($content !== null) {
                $sections[$section] = $content;
            }
        }

        return $sections;
    }

    /**
     * Draft sections for owner preview (never served publicly).
     *
     * @return array<string, array<string, mixed>>
     */
    public function draftSections(Tenant $tenant, string $locale): array
    {
        $sections = [];
        foreach (self::SECTIONS as $section) {
            foreach (array_unique([$locale, 'bn', 'en']) as $candidate) {
                $row = SiteContent::withoutTenantScope()
                    ->where('tenant_id', $tenant->id)
                    ->where('section_key', $section)
                    ->where('locale', $candidate)
                    ->first();
                if ($row !== null && $row->content !== []) {
                    $sections[$section] = $row->content;
                    break;
                }
            }
        }

        return $sections;
    }

    private function assertSectionLocale(string $section, string $locale): void
    {
        if (! in_array($section, self::SECTIONS, true) || ! in_array($locale, self::LOCALES, true)) {
            throw ValidationException::withMessages(['section' => 'Unknown site section or locale.']);
        }
    }
}
