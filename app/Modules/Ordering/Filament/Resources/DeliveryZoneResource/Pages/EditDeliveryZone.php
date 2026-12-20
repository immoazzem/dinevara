<?php

namespace App\Modules\Ordering\Filament\Resources\DeliveryZoneResource\Pages;

use App\Modules\Ordering\Filament\Resources\DeliveryZoneResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDeliveryZone extends EditRecord
{
    protected static string $resource = DeliveryZoneResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        DeliveryZoneResource::assertBranchPermitted((int) $data['branch_id']);

        return $data;
    }
}
