<?php

namespace App\Modules\Ordering\Filament\Resources\DeliveryZoneResource\Pages;

use App\Modules\Ordering\Filament\Resources\DeliveryZoneResource;
use Filament\Resources\Pages\CreateRecord;

class CreateDeliveryZone extends CreateRecord
{
    protected static string $resource = DeliveryZoneResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        DeliveryZoneResource::assertBranchPermitted((int) $data['branch_id']);

        return $data;
    }
}
