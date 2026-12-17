<?php

namespace App\Modules\Cms\Filament\Resources\MediaResource\Pages;

use App\Modules\Cms\Filament\Resources\MediaResource;
use App\Modules\Cms\MediaService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditMedia extends EditRecord
{
    protected static string $resource = MediaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->using(fn ($record) => app(MediaService::class)->delete($record)),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['upload']);

        return $data;
    }
}
