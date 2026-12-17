<?php

namespace App\Modules\Cms\Filament\Resources\MediaResource\Pages;

use App\Modules\Cms\Filament\Resources\MediaResource;
use App\Modules\Cms\MediaService;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class CreateMedia extends CreateRecord
{
    protected static string $resource = MediaResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $upload = $data['upload'];
        $file = $upload instanceof TemporaryUploadedFile
            ? new UploadedFile($upload->getRealPath(), $upload->getClientOriginalName(), $upload->getMimeType(), null, true)
            : $upload;

        $membershipId = app(TenantContext::class)->membership()?->id;

        $tenant = Filament::getTenant();
        assert($tenant instanceof Tenant);

        return app(MediaService::class)->storeUploaded(
            $file,
            $tenant,
            $data['branch_id'] ?? null,
            $data['alt_en'] ?? null,
            $data['alt_bn'] ?? null,
            $membershipId,
        );
    }
}
