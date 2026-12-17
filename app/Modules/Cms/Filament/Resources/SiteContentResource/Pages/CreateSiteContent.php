<?php

namespace App\Modules\Cms\Filament\Resources\SiteContentResource\Pages;

use App\Modules\Cms\Filament\Resources\SiteContentResource;
use App\Modules\Cms\SiteContentService;
use App\Modules\Platform\Models\Tenant;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateSiteContent extends CreateRecord
{
    protected static string $resource = SiteContentResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return EditSiteContent::packContent($data);
    }

    protected function handleRecordCreation(array $data): Model
    {
        $tenant = Filament::getTenant();
        assert($tenant instanceof Tenant);
        $row = app(SiteContentService::class)->saveDraft($tenant, $data['section_key'], $data['locale'], $data['content']);

        return $row;
    }
}
