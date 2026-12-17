<?php

use App\Modules\Cms\MediaService;
use App\Modules\Cms\Models\Media;
use App\Modules\Cms\Models\SiteContentRevision;
use App\Modules\Cms\SiteContentService;
use App\Modules\Platform\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

function cmsTenant(string $slug = 'dhaka-darbar'): Tenant
{
    return Tenant::factory()->create(['slug' => $slug]);
}

test('drafts are not public until published, publish creates a revision', function () {
    $tenant = cmsTenant();
    $service = app(SiteContentService::class);

    $service->saveDraft($tenant, 'hero', 'bn', ['headline' => 'ঢাকার সেরা কাচ্চি']);
    expect($service->published($tenant, 'hero', 'bn'))->toBeNull();

    $revision = $service->publish($tenant, 'hero', 'bn');
    expect($revision->revision_no)->toBe(1)
        ->and($service->published($tenant, 'hero', 'bn'))->toBe(['headline' => 'ঢাকার সেরা কাচ্চি']);

    // Editing the draft does not change what the public sees.
    $service->saveDraft($tenant, 'hero', 'bn', ['headline' => 'নতুন হেডলাইন']);
    expect($service->published($tenant, 'hero', 'bn'))->toBe(['headline' => 'ঢাকার সেরা কাচ্চি']);

    $service->publish($tenant, 'hero', 'bn');
    expect($service->published($tenant, 'hero', 'bn'))->toBe(['headline' => 'নতুন হেডলাইন'])
        ->and(SiteContentRevision::withoutTenantScope()->count())->toBe(2);
});

test('rollback republishes an older revision as a new revision', function () {
    $tenant = cmsTenant();
    $service = app(SiteContentService::class);

    $service->saveDraft($tenant, 'about', 'en', ['body' => 'First version']);
    $first = $service->publish($tenant, 'about', 'en');
    $service->saveDraft($tenant, 'about', 'en', ['body' => 'Second version']);
    $service->publish($tenant, 'about', 'en');

    $rolled = $service->rollback($first);
    expect($rolled->revision_no)->toBe(3)
        ->and($service->published($tenant, 'about', 'en'))->toBe(['body' => 'First version'])
        ->and(SiteContentRevision::withoutTenantScope()->count())->toBe(3);
});

test('published content falls back Bengali-first and stays tenant isolated', function () {
    $a = cmsTenant('tenant-a');
    $b = cmsTenant('tenant-b');
    $service = app(SiteContentService::class);

    $service->saveDraft($a, 'visit', 'bn', ['address' => 'মোহাম্মদপুর, ঢাকা']);
    $service->publish($a, 'visit', 'bn');

    expect($service->published($a, 'visit', 'en'))->toBe(['address' => 'মোহাম্মদপুর, ঢাকা'])
        ->and($service->published($b, 'visit', 'bn'))->toBeNull();

    $service->unpublish($a, 'visit', 'bn');
    expect($service->published($a, 'visit', 'bn'))->toBeNull();
});

test('unknown sections are rejected', function () {
    $tenant = cmsTenant();
    app(SiteContentService::class)->saveDraft($tenant, 'nope', 'bn', []);
})->throws(ValidationException::class);

test('media uploads are tenant scoped with variants and alt text', function () {
    Storage::fake('public');
    $tenant = cmsTenant();
    $other = cmsTenant('tenant-b');

    $file = UploadedFile::fake()->image('biryani.jpg', 2000, 1200);
    $media = app(MediaService::class)->storeUploaded($file, $tenant, null, 'Mutton kacchi biryani', 'মাটন কাচ্চি বিরিয়ানি');

    expect($media->path)->toStartWith('media/'.$tenant->id.'/')
        ->and($media->width)->toBe(2000)
        ->and($media->alt('bn'))->toBe('মাটন কাচ্চি বিরিয়ানি')
        ->and($media->alt('en'))->toBe('Mutton kacchi biryani');
    Storage::disk('public')->assertExists($media->path);

    if (extension_loaded('gd')) {
        expect($media->variants)->toHaveKeys(['thumb', 'medium', 'large'])
            ->and($media->srcset())->toContain('400w');
        Storage::disk('public')->assertExists($media->variants['thumb']);
    }

    expect(Media::withoutTenantScope()->where('tenant_id', $other->id)->count())->toBe(0);
});

test('media pipeline rejects non-image uploads', function () {
    Storage::fake('public');
    $tenant = cmsTenant();
    $file = UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf');
    app(MediaService::class)->storeUploaded($file, $tenant);
})->throws(ValidationException::class);
